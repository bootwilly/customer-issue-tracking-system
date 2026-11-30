<?php

namespace App\Services\Pm;

use App\Exceptions\BusinessException;
use App\Models\ActivityEvent;
use App\Models\User;
use App\Repositories\EventRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\UnitOfWork;
use App\Services\Collab\WatchService;
use App\Services\IssueReassignmentService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class BulkReassignmentService
{
    public function __construct(
        private IssueReassignmentService $assignments,
        private ProjectRepository $projects,
        private EventRepository $events,
        private WatchService $watch,
        private WorkflowService $wf,
        private UnitOfWork $uow,
    ) {}

    private function remember(User $actor, int $pid, string $step, array $data): string
    {
        $token = (string) Str::uuid();
        Cache::put("handover:{$actor->id}:$pid:$step:$token", $data, now()->addHour());

        return $token;
    }

    private function recall(User $actor, int $pid, string $step, string $token): array
    {
        return Cache::get("handover:{$actor->id}:$pid:$step:$token") ?? throw new BusinessException('選取資料已失效，請重新選取工作。');
    }

    public function selection(User $actor, int $pid, string $scope, string $role, ?int $owner): array
    {
        $closure = $scope === 'close';
        $owners = $this->assignments->work($pid, $role, $closure, null);
        $roleLabels = array_intersect_key($this->wf->lookupMapAll('role_label'), array_flip(['dev', 'test']));
        $roleLabel = $roleLabels[$role] ?? $role;
        $targets = collect();
        $rows = [];
        $token = null;
        if ($owner && $owners->has($owner)) {
            $devStage = $this->wf->lookupValue('stage_role', 'dev');
            foreach ($this->assignments->work($pid, $role, $closure, $owner) as $i) {
                $rows[$i->id] = [
                    'id' => $i->id, 'no' => $i->issue_no, 'title' => $i->title, 'task' => $i->task_id,
                    'status' => $this->wf->label('issue', $i->status),
                    'work' => $closure ? "第 {$i->round} 輪收尾" : $this->workLabel($role, $i->stage, $devStage),
                ];
            }
            $targets = $this->assignments->candidates($pid, $role)->except($owner);
            $token = $this->remember($actor, $pid, 'list', compact('scope', 'role', 'owner', 'rows', 'roleLabel') + ['oldName' => $owners[$owner]]);
        }

        return compact('scope', 'role', 'roleLabel', 'roleLabels', 'owners', 'owner', 'targets', 'rows', 'token');
    }

    public function preview(User $actor, int $pid, string $token, array $ids, int $next, string $reason): array
    {
        $data = $this->recall($actor, $pid, 'list', $token);
        $rows = array_intersect_key($data['rows'], array_flip($ids));
        if (! $rows || count($rows) !== count($ids)) {
            throw new BusinessException('選取資料與本次清單不符，請重新選取。');
        }
        $target = $this->target($pid, $data, $next);
        $data['rows'] = $rows;
        $data += ['next' => $next, 'newName' => $target->name, 'reason' => $reason];

        return $data + ['token' => $this->remember($actor, $pid, 'confirm', $data)];
    }

    private function workLabel(string $role, ?string $stage, string $devStage): string
    {
        return $role === 'test' && $stage === $devStage ? '預派測試' : '當前工作';
    }

    private function target(int $pid, array $data, int $next): User
    {
        $target = $this->assignments->candidates($pid, $data['role'])->get($next);
        if (! $target || $next === $data['owner']) {
            throw new BusinessException('請選擇同專案具對應權限、啟用中的其他負責人。');
        }

        return $target;
    }

    public function confirm(User $actor, int $pid, string $token): ActivityEvent
    {
        return $this->uow->run(function () use ($actor, $pid, $token) {
            // Serialize confirmations so retries return the original receipt, even after a later transfer back.
            $this->projects->lockForHandover($pid);
            $receipt = $this->events->handoverByToken($pid, $actor->id, $token);
            if ($receipt) {
                return $receipt;
            }
            $data = $this->recall($actor, $pid, 'confirm', $token);
            $target = $this->target($pid, $data, $data['next']);
            $data['newName'] = $target->name;
            $devStage = $this->wf->lookupValue('stage_role', 'dev');
            $rows = $skipped = $audiences = [];
            $canView = [];
            foreach ($data['rows'] as $row) {
                $issue = $this->assignments->transfer($actor, $pid, $row['id'], $data['role'], $data['owner'], $target, $row['task'], $data['reason'], $data['oldName'], $token);
                if (is_string($issue)) {
                    $skipped[] = ['no' => $row['no'], 'reason' => $issue];

                    continue;
                }
                $work = $row['task'] ? $row['work'] : $this->workLabel($data['role'], $issue->stage, $devStage);
                $rows[$issue->id] = ['id' => $issue->id, 'no' => $issue->issue_no, 'work' => $work];
                foreach ($this->watch->issueRecipientUsers($issue, $actor->id, [$data['owner'], $target->id]) as $user) {
                    $canView[$user->id] ??= ($user->is_admin || $this->projects->isMember($pid, $user->id)) && $this->wf->can($user, 'issue.view', $pid);
                    if ($canView[$user->id]) {
                        $audiences[$user->id][] = $issue->id;
                    }
                }
            }
            $payload = compact('token', 'rows', 'skipped', 'audiences') + ['applied' => count($rows)] + array_diff_key($data, ['rows' => true]);
            $receipt = $this->events->log($pid, 'handover', $pid, 'assignee_changed', null, null, $actor->id, $payload);
            $mail = $this->wf->setting('mail.enabled', '0') === '1';
            foreach ($audiences as $uid => $ids) {
                $title = $data['roleLabel'].' 批次改派 · '.count($ids).' 張 · '.$data['oldName'].' → '.$target->name;
                $this->events->notify([$uid], $pid, Str::limit($title, 145), "/pm/handovers/{$receipt->id}", $mail);
            }

            return $receipt;
        });
    }

    public function receipt(User $user, int $pid, int $id): ?array
    {
        $event = $this->events->handoverReceipt($pid, $id);
        if (! $event) {
            return null;
        }
        $data = $event->payload;
        $operator = $user->id === $event->actor_id && $this->wf->can($user, 'issue.dispatch', $pid);
        if (! $operator) {
            $ids = $data['audiences'][$user->id] ?? [];
            if (! $ids) {
                return null;
            }
            $data['rows'] = array_intersect_key($data['rows'], array_flip($ids));
            $data['skipped'] = [];
        }

        return collect($data)->only(['roleLabel', 'oldName', 'newName', 'scope', 'reason', 'rows', 'skipped'])->all();
    }
}
