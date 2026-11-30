<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Issue;
use App\Models\User;
use App\Repositories\EventRepository;
use App\Repositories\IssueCloseRepository;
use App\Repositories\IssueRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\UnitOfWork;
use App\Repositories\UserRepository;
use App\Services\Collab\WatchService;
use Illuminate\Support\Collection;

class IssueReassignmentService
{
    private const FIELDS = ['dev' => 'assignee_dev_id', 'test' => 'assignee_test_id'];

    public function __construct(
        private IssueRepository $issues,
        private IssueCloseRepository $tasks,
        private ProjectRepository $projects,
        private UserRepository $users,
        private EventRepository $events,
        private WorkflowService $wf,
        private WatchService $watch,
        private UnitOfWork $uow,
    ) {}

    /** The form and the locked write must agree on the owner and the work being reassigned. */
    private function assignments(Issue $issue, Collection $tasks): array
    {
        if ($this->wf->status('issue', $issue->status)->is_terminal) {
            return [];
        }
        $assignments = [];
        if ($issue->close_target !== null) {
            foreach ($tasks->where('round', $tasks->max('round'))->where('status', 'pending') as $task) {
                if (isset(self::FIELDS[$task->role])) {
                    $assignments[$task->role] = ['owner' => $task->user_id, 'task' => $task->id];
                }
            }

            return $assignments;
        }
        foreach (self::FIELDS as $role => $field) {
            if ($issue->{$field} !== null || ($role === 'test' && $issue->stage === $this->wf->lookupValue('stage_role', 'dev'))) {
                $assignments[$role] = ['owner' => $issue->{$field}, 'task' => null];
            }
        }

        return $assignments;
    }

    public function candidates(int $pid, string $role): Collection
    {
        return $this->projects->internalAssignees($pid, IssueService::ASSIGNEE_PERMISSION[self::FIELDS[$role]]);
    }

    public function options(User $actor, Issue $issue, Collection $history): array
    {
        if (! $actor->seesInternal() || ! $this->wf->can($actor, 'issue.dispatch', $issue->project_id)) {
            return [];
        }
        $options = $this->assignments($issue, $history);
        foreach ($options as $role => $assignment) {
            $options[$role]['users'] = $this->candidates($issue->project_id, $role)->except([$assignment['owner']]);
        }

        return $options;
    }

    public function change(User $actor, int $pid, int $issueId, string $role, ?int $previous, int $next, ?int $taskId, string $reason): void
    {
        $this->wf->authorize($actor, 'issue.dispatch', $pid);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new BusinessException('請填寫 500 字以內的改派原因。');
        }

        $this->uow->run(function () use ($actor, $pid, $issueId, $role, $previous, $next, $taskId, $reason) {
            if ($previous === $next || ! isset(self::FIELDS[$role])) {
                throw new BusinessException('請選擇不同的負責人及有效的角色。');
            }
            $target = $this->candidates($pid, $role)->get($next) ?? throw new BusinessException('新負責人必須是本專案具對應權限的啟用中內部人員。');
            $oldName = $previous === null ? '未指派' : ($this->users->find($previous)?->name ?? "#{$previous}");
            $issue = $this->transfer($actor, $pid, $issueId, $role, $previous, $target, $taskId, $reason, $oldName);
            if (is_string($issue)) {
                throw new BusinessException($issue);
            }
            $recipients = [$next];
            if ($previous !== null && $this->projects->isMember($pid, $previous)) {
                $recipients[] = $previous;
            }
            $label = $this->wf->lookupLabel('role_label', $role);
            $work = $taskId ? '第 '.$this->tasks->maxRound($issueId)." 輪 {$label} 收尾" : $label;
            $this->watch->notifyIssue($issue, "{$issue->issue_no} {$work}負責人已變更", $actor->id, $recipients);
        });
    }

    private function eligibleStatuses(string $role, bool $closure): array
    {
        $active = $this->wf->statusMap('issue')->where('is_terminal', false);
        if (! $closure) {
            $stages = [$this->wf->lookupValue('stage_role', 'dev')];
            if ($role === 'test') {
                $stages[] = $this->wf->lookupValue('stage_role', 'test');
            }
            $active = $active->whereIn('stage', $stages);
        }

        return $active->keys()->all();
    }

    public function work(int $pid, string $role, bool $closure, ?int $owner): Collection
    {
        return $this->issues->handoverWork($pid, $role, self::FIELDS[$role], $closure, $this->eligibleStatuses($role, $closure), $owner);
    }

    /** Inside the caller's transaction. A string is a stale row; no writes have occurred. */
    public function transfer(User $actor, int $pid, int $issueId, string $role, ?int $previous, User $target, ?int $taskId, string $reason, string $oldName, ?string $batchId = null): Issue|string
    {
        $issue = $this->issues->findForUpdate($issueId);
        if (! $issue || $issue->project_id !== $pid || ! $actor->seesInternal()) {
            return '找不到這張內部單，可能已移至回收筒。';
        }
        if ($this->wf->status('issue', $issue->status)->is_terminal) {
            return '單據已結束（'.$this->wf->label('issue', $issue->status).'）。';
        }
        if (($issue->close_target !== null) !== ($taskId !== null)) {
            return $taskId === null ? '單據已進入結案收尾。' : '原收尾已撤回。';
        }
        if ($batchId && ! in_array($issue->status, $this->eligibleStatuses($role, $taskId !== null), true)) {
            return '該角色的工作已結束或已移交下一階段。';
        }
        $pending = $taskId === null ? collect() : $this->tasks->pending($issueId, $this->tasks->maxRound($issueId));
        $assignment = $this->assignments($issue, $pending)[$role] ?? null;
        if ($taskId !== null && ($assignment['task'] ?? null) !== $taskId) {
            if ($this->tasks->taskStatus($issueId, $taskId) === 'done') {
                return '該輪收尾工作已完成。';
            }

            return '原收尾任務已撤回或輪次已更換。';
        }
        if (! $assignment || $assignment['owner'] !== $previous) {
            return '負責人已變更。';
        }
        $next = $target->id;
        $task = $taskId === null ? null : $pending->firstWhere('id', $taskId);
        if ($task) {
            $this->tasks->changeOwner($task, $next);
        } else {
            $this->issues->saveWithAssignment($issue, [self::FIELDS[$role] => $next], $actor);
        }
        $label = $this->wf->lookupLabel('role_label', $role);
        $work = $task ? "第 {$task->round} 輪 {$label} 收尾" : $label;
        $this->events->log($pid, 'issue', $issueId, 'assignee_changed', null, null, $actor->id, [
            'batch_id' => $batchId, 'issue' => $issue->issue_no, 'role' => $role, 'previous_id' => $previous, 'next_id' => $next,
            'previous_name' => $oldName, 'next_name' => $target->name, 'reason' => $reason,
            'task_id' => $taskId, 'round' => $task?->round, 'note' => "{$work}：{$oldName} → {$target->name}。原因：{$reason}",
        ]);
        $this->watch->autoWatchIssue($issue, [$next]);

        return $issue;
    }
}
