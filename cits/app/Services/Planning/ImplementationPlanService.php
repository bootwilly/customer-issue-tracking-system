<?php

namespace App\Services\Planning;

use App\Models\User;
use App\Repositories\ImplementationPlanRepository;
use App\Repositories\ProjectRepository;
use App\Services\WorkflowService;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ImplementationPlanService
{
    public function __construct(
        private ImplementationPlanRepository $repo,
        private ProjectRepository $projects,
        private PlanCalendar $calendar,
    ) {}

    public function access(User $user, int $project): bool
    {
        abort_unless($user->isActive() && $user->seesInternal() && $this->projects->isMember($project, $user->id), 403);

        return in_array(config('implementation.pm_role'), $this->projects->roleNames($user, $project), true);
    }

    public function create(User $user, int $project, string $name, string $requestKey): int
    {
        abort_unless($this->access($user, $project), 403);

        return $this->repo->create($project, $user->id, $name, $requestKey);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['plan' => $message]);
        }
    }

    private function days(?string $text, string $start, string $end): array
    {
        $days = preg_split('/[\s,，]+/u', trim($text ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($days as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $this->check($parsed && $parsed->format('Y-m-d') === $date && $date >= $start && $date <= $end, '指定日期必須有效且落在任務期間。');
        }

        return array_values(array_unique($days));
    }

    private function saveTask(int $id, ?object $task, array $state, array $input): void
    {
        abort_unless($state['phases']->where('plan_id', $id)->has($input['phase_id']), 404);
        $data = Arr::only($input, ['phase_id', 'kind', 'title', 'owner_id', 'starts_on', 'ends_on', 'criterion']);
        $this->check($data['kind'] !== 'milestone' || $data['starts_on'] === $data['ends_on'], '里程碑的起訖日須為同一天。');
        foreach (['exception_days', 'participation_days'] as $key) {
            $data[$key] = json_encode($this->days($input[$key] ?? null, $data['starts_on'], $data['ends_on']));
        }
        $exceptions = json_decode($data['exception_days'], true);
        $this->check($this->calendar->working($data['starts_on'], $exceptions) && $this->calendar->working($data['ends_on'], $exceptions), '起訖日期須為工作日，或列為此任務的例外日。');
        foreach (json_decode($data['participation_days'], true) as $day) {
            $this->check($this->calendar->working($day, $exceptions), '非工作日的投入日期須同時列為例外日。');
        }
        $this->repo->saveTask($id, $task?->id, $data);
    }

    private function reportProgress(User $user, int $project, int $id, object $task, array $state, array $input): void
    {
        abort_unless((int) $task->owner_id === (int) $user->id, 403);
        if (! empty($input['actual_on'])) {
            $open = $this->repo->issues($project);
            $statuses = app(WorkflowService::class)->statusMap('issue');
            foreach ($state['impacts']->where('task_id', $task->id)->where('kind', 'blocked')->whereNull('waived_at') as $impact) {
                $blocked = $open->get($impact->issue_id);
                $this->check(! $blocked || $statuses->get($blocked->status)?->is_terminal, '仍有未放行的阻塞，請先處理。');
            }
        }
        $this->repo->saveTask($id, $task->id, Arr::only($input, ['forecast_on', 'actual_on', 'risk_note']));
    }

    private function assignIssue(User $user, int $project, int $id, ?object $task, object $issue, array $state, array $input): void
    {
        if (! empty($input['meeting_item_id'])) {
            $item = $this->repo->meetings($project)->get($input['meeting_item_id']);
            $this->check($item && (int) $item->issue_id === (int) $issue->id, '請選擇連結此問題的會議項目。');
        }
        $previous = $state['assignments']->get($issue->id);
        if ($previous && (int) $previous->plan_id !== $id) {
            $this->check(! $state['archivedIds']->has($previous->plan_id), '原所屬計畫已封存，無法轉派。');
            $this->check((int) ($input['from_plan'] ?? 0) === (int) $previous->plan_id, '跨計畫轉派時，請確認原所屬計畫。');
        }
        $current = $input['decision'] === 'current';
        $this->check(! $current || ! $task || $task->kind === 'task', '主任務請選擇任務；里程碑可登記交付影響。');
        $added = $current && ! empty($input['scope_added']);
        $this->check(! $added || filled($input['reason'] ?? null), '追加項目須記錄理由。');
        $this->repo->assign($id, $issue->id, [
            'task_id' => $current ? $task?->id : null, 'decision' => $input['decision'], 'scope_added' => $added,
            'reason' => $input['reason'] ?? null, 'meeting_item_id' => $input['meeting_item_id'] ?? $previous?->meeting_item_id, 'decided_by' => $user->id,
        ]);
    }

    /** Compare approved scope and dates independently of forecasts, actuals and risk updates. */
    private function commitments(array $snapshot): array
    {
        $fields = [
            'phases' => ['id', 'name'],
            'tasks' => ['id', 'phase_id', 'kind', 'title', 'criterion', 'starts_on', 'ends_on'],
            'dependencies' => ['id', 'task_id', 'predecessor_id'],
            'assignments' => ['issue_id', 'task_id', 'scope_added'],
        ];
        $result = [];
        foreach ($fields as $key => $columns) {
            $records = collect($snapshot[$key]);
            if ($key === 'assignments') {
                $records = $records->where('decision', 'current');
            }
            $result[$key] = $records->sortBy($columns[0])->map(fn ($record) => Arr::only((array) $record, $columns))->values()->all();
        }

        return $result;
    }

    public function previewGantt(User $user, int $project, int $id, array $input): array
    {
        abort_unless($this->access($user, $project), 403);
        $state = $this->repo->state($project);
        $plan = $state['plans']->get($id);
        abort_unless($plan, 404);
        abort_if((int) $plan->revision !== (int) $input['revision'], 409, '計畫已更新，請重新整理。');
        $preview = app(GanttPreview::class)->calculate($id, $state, $input);
        $preview['confirm'] = hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR));
        unset($preview['moves']);

        return $preview;
    }

    public function change(User $user, int $project, int $id, string $op, array $input): void
    {
        $pm = $this->access($user, $project);
        abort_unless($pm || in_array($op, ['report', 'action_result'], true), 403);
        $this->repo->change($project, $id, $input['revision'], function ($plan, $state) use ($user, $project, $id, $op, $input, $pm) {
            if ($op === 'gantt-save') {
                $preview = app(GanttPreview::class)->calculate($id, $state, $input);
                $this->check(hash_equals(hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)), $input['confirm']), '預覽已變更，請重新預覽。');
                $this->check((bool) $preview['moves'], '日期沒有變更。');
                $this->check(! $preview['conflict'] || ! empty($input['retain']), '請明確確認保留撞期。');
                $this->check(! $preview['reason_required'] || filled($input['reason'] ?? null), '請填寫本批改期原因。');
                foreach ($preview['moves'] as $taskId => $dates) {
                    $this->repo->saveTask($id, $taskId, $dates);
                }
                $this->repo->recordScheduleChange($id, $user->id, $input['reason'] ?? null,
                    array_values(array_filter($preview['rows'], fn ($row) => $row['changed'])));

                return;
            }
            if ($op === 'archive') {
                $this->repo->archive($id, $user->id);

                return;
            }
            if ($op === 'restore') {
                $this->check(filled($input['reason'] ?? null), '請填寫解除封存原因。');
                $this->repo->restore($id, $user->id, trim($input['reason']));

                return;
            }
            $tasks = $state['tasks']->where('plan_id', $id);
            $links = $state['links']->whereIn('task_id', $tasks->keys());
            $members = $this->repo->members($project);
            $task = isset($input['task_id']) ? $tasks->get($input['task_id']) : null;
            if (isset($input['task_id'])) {
                abort_unless($task, 404);
            }
            if (isset($input['owner_id'])) {
                $this->check($members->has($input['owner_id']), '主責須為本專案的有效內部成員。');
            }
            if (isset($input['issue_id'])) {
                $issue = $this->repo->issues($project)->get($input['issue_id']);
                abort_unless($issue, 404);
            }
            switch ($op) {
                case 'phase':
                    $this->repo->addPhase($id, $input['name']);
                    break;
                case 'task':
                    $this->saveTask($id, $task, $state, $input);
                    break;
                case 'report':
                    $this->reportProgress($user, $project, $id, $task, $state, $input);
                    break;
                case 'assign':
                    $this->assignIssue($user, $project, $id, $task, $issue, $state, $input);
                    break;
                case 'impact':
                    $existing = $state['impacts']->where('task_id', $task->id)->firstWhere('issue_id', $issue->id);
                    if (! $existing || $existing->kind !== $input['kind']) {
                        $this->repo->impact($task->id, $issue->id, ['kind' => $input['kind'], 'waiver_reason' => null, 'waived_by' => null, 'waived_at' => null]);
                    }
                    break;
                case 'waive':
                    $impact = $state['impacts']->where('task_id', $task->id)->firstWhere('issue_id', $issue->id);
                    $this->check($impact && $impact->kind === 'blocked' && ! $impact->waived_at && $task->kind === 'milestone', '請選擇仍受阻塞的里程碑。');
                    $approved = now();
                    $this->repo->impact($task->id, $issue->id, ['waiver_reason' => $input['reason'], 'waived_by' => $user->id, 'waived_at' => $approved]);
                    $this->repo->recordWaiver(['task_id' => $task->id, 'issue_no' => $issue->issue_no, 'reason' => $input['reason'], 'approved_by' => $user->id, 'approved_at' => $approved]);
                    break;
                case 'dependency':
                    abort_unless($tasks->has($input['predecessor_id']), 404);
                    $this->calendar->preview($tasks, $links->concat([(object) ['task_id' => $task->id, 'predecessor_id' => $input['predecessor_id']]]));
                    $this->repo->dependency($task->id, $input['predecessor_id']);
                    break;
                case 'reschedule':
                    $moves = $this->calendar->preview($tasks, $links);
                    $this->check(hash_equals(hash('sha256', json_encode($moves)), $input['preview']), '預覽已變更，請重新檢查。');
                    foreach ($moves as $taskId => $dates) {
                        $this->repo->saveTask($id, $taskId, $dates);
                    }
                    break;
                case 'baseline':
                    $this->check($tasks->isNotEmpty(), '請先建立任務或里程碑。');
                    $snapshot = ['phases' => $state['phases']->where('plan_id', $id)->values(), 'tasks' => $tasks->values(), 'dependencies' => $links->values(),
                        'assignments' => $state['assignments']->where('plan_id', $id)->values(), 'impacts' => $state['impacts']->whereIn('task_id', $tasks->keys())->values()];
                    $versions = $state['baselines']->where('plan_id', $id);
                    if ($last = $versions->last()) {
                        $prior = json_decode($last->snapshot, true, 512, JSON_THROW_ON_ERROR);
                        $this->check($this->commitments($snapshot) != $this->commitments($prior), '範圍與排程承諾未變更；預估與實績更新不需發布新版。');
                    }
                    $this->repo->baseline(['plan_id' => $id, 'version' => 1 + $versions->count(),
                        'reason' => $input['reason'], 'published_by' => $user->id, 'published_at' => now(), 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
                    break;
                case 'threshold':
                    $this->repo->threshold($id, $input['buffer_days']);
                    break;
                case 'action':
                    $this->repo->action(Arr::only($input, ['task_id', 'owner_id', 'contact', 'next_action', 'follow_on']) + ['recorded_by' => $user->id, 'recorded_at' => now()]);
                    break;
                case 'action_owner':
                    $action = $state['actions']->get($input['action_id']);
                    abort_unless($action && $tasks->has($action->task_id) && ! $action->closed_at, 404);
                    $this->repo->updateAction($action->id, ['owner_id' => $input['owner_id']]);
                    break;
                case 'action_result':
                    $action = $state['actions']->get($input['action_id']);
                    abort_unless($action && $tasks->has($action->task_id), 404);
                    abort_unless($pm || (int) $action->owner_id === (int) $user->id, 403);
                    $this->check(! $action->closed_at, '此追蹤事項已結案。');
                    $this->repo->updateAction($action->id, ['outcome' => $input['outcome'], 'closed_at' => now()]);
                    break;
            }
        }, $op === 'restore');
    }
}
