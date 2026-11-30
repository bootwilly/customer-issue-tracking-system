<?php

namespace App\Services\Planning;

use App\Models\User;
use App\Repositories\ImplementationPlanRepository;
use App\Repositories\ProjectRepository;
use App\Services\WorkflowService;
use Illuminate\Support\Collection;

class PlanReviewService
{
    public const TABS = ['repairs' => '修復進度', 'risk' => '延期風險', 'actions' => '協調追蹤', 'load' => '人力重疊', 'scope' => '會議與範圍', 'handover' => '未完成工作交接'];

    public const COLUMNS = ['plan' => '計畫', 'title' => '項目', 'status' => '狀態', 'owner' => '主責', 'date' => '預估／追蹤日', 'delivery' => '影響交付', 'detail' => '說明'];

    public function __construct(private ImplementationPlanRepository $repo, private ProjectRepository $projects,
        private ImplementationPlanService $service, private WorkflowService $workflow, private PlanCalendar $calendar) {}

    public function dashboard(User $user, int $project, array $filter, bool $withHistory = false): array
    {
        $pm = $this->service->access($user, $project);
        $archived = (bool) ($filter['archived'] ?? false);
        $s = $this->repo->state($project, $archived);
        $history = $s['archiveHistory'];
        $plans = $s['plans'];
        $selected = (int) ($filter['plan'] ?? 0);
        abort_if($selected && ! $plans->has($selected), 404);
        $s['scheduleHistory'] = $withHistory && $selected ? $this->repo->scheduleHistory($project, $selected) : collect();
        $members = $this->repo->members($project);
        $issues = $this->repo->issues($project);
        $meetings = $this->repo->meetings($project);
        $names = $this->repo->names(array_merge($s['scheduleHistory']->pluck('changed_by')->all(), $history->pluck('archived_by')->all(), $history->pluck('restored_by')->all(), $s['tasks']->pluck('owner_id')->all(), $s['actions']->pluck('owner_id')->all(),
            $s['waivers']->pluck('approved_by')->all(), $s['baselines']->pluck('published_by')->all(),
            $issues->pluck('assignee_dev_id')->all(), $issues->pluck('assignee_test_id')->all(), $issues->pluck('created_by')->all()));
        $statuses = $this->workflow->statusMap('issue');
        $testStages = [$this->workflow->lookupValue('stage_role', 'test'), $this->workflow->lookupValue('stage_role', 'release')];
        $open = $issues->reject(fn ($i) => $statuses->get($i->status)?->is_terminal);

        $tab = $filter['tab'] ?? 'repairs';
        $today = now('Asia/Taipei')->toDateString();
        $rows = collect();
        $impacts = $s['impacts']->whereIn('issue_id', $issues->keys());
        $activeImpacts = $impacts->whereIn('issue_id', $open->keys());
        $impactsByTask = $activeImpacts->groupBy('task_id');
        $impactsByIssue = $activeImpacts->groupBy('issue_id');
        $assignmentsByTask = $s['assignments']->groupBy('task_id');
        $successors = $s['links']->groupBy('predecessor_id');
        $followUps = $s['actions']->whereNull('closed_at')->sortBy('follow_on')->groupBy('task_id');
        $meetingsByIssue = $meetings->groupBy('issue_id');
        $taskInfo = [];
        $snapshots = [];
        foreach ($s['baselines'] as $base) {
            $snapshot = json_decode($base->snapshot, true, 512, JSON_THROW_ON_ERROR);
            $snapshots[$base->plan_id][$base->version] = collect($snapshot['tasks'])->keyBy('id');
        }
        $add = function ($planId, $title, $status, $owner, $date, $delivery, $detail, $priority = 1, $code = null, $gate = false, $followDate = null) use ($rows, $plans) {
            $rows->push(['plan_id' => $planId, 'plan' => $plans->get($planId)?->name, 'title' => $title, 'status' => $status, 'owner' => $owner,
                'date' => $date, 'delivery' => $delivery, 'detail' => $detail, 'priority' => $priority, 'status_code' => $code, 'gate' => $gate, 'follow_date' => $followDate]);
        };
        foreach ($s['tasks'] as $t) {
            $refs = $impactsByTask->get($t->id, collect());
            $blocks = $refs->where('kind', 'blocked')->whereNull('waived_at');
            $linked = $assignmentsByTask->get($t->id, collect())->map(fn ($a) => $issues->get($a->issue_id))->filter()
                ->reject(fn ($i) => $statuses->get($i->status)?->is_excluded);
            $versions = $snapshots[$t->plan_id] ?? [];
            $first = $versions ? reset($versions)->get($t->id) : null;
            $latest = $versions ? end($versions)->get($t->id) : null;
            $taskInfo[$t->id] = ['total' => $linked->count(), 'released' => $linked->filter(fn ($i) => $statuses->get($i->status)?->is_released)->count(),
                'first' => $first['ends_on'] ?? null, 'latest' => $latest['ends_on'] ?? null, 'latestStart' => $latest['starts_on'] ?? null,
                'blocks' => $blocks, 'refs' => $refs];
            if ($tab !== 'risk') {
                continue;
            }
            $reasons = [];
            if (! $t->actual_on) {
                if ($t->ends_on < $today) {
                    $reasons[] = '已逾期';
                }
                if ($t->forecast_on && $t->forecast_on > $t->ends_on) {
                    $reasons[] = '預估會晚';
                }
                if ($blocks->isNotEmpty()) {
                    $reasons[] = '阻塞待重估';
                }
                if ($t->risk_note) {
                    $reasons[] = $t->risk_note;
                }
            }
            $targets = [];
            foreach ($successors->get($t->id, collect()) as $link) {
                $next = $s['tasks']->get($link->task_id);
                if (! $next || $next->actual_on) {
                    continue;
                }
                $finish = $t->actual_on ?: max($t->ends_on, $t->forecast_on ?? '');
                $buffer = $this->calendar->buffer($finish, $next->starts_on, json_decode($next->exception_days ?? '[]', true) ?: []);
                if ($buffer <= $plans[$t->plan_id]->buffer_days) {
                    $reasons[] = $finish >= $next->starts_on ? '前置與後項撞期' : "緩衝剩 {$buffer} 工作天";
                    $targets[] = $next;
                }
            }
            if ($reasons) {
                $refsText = $blocks->map(fn ($b) => $open[$b->issue_id]->issue_no)->implode('、');
                $gate = $t->kind === 'milestone' || collect($targets)->contains('kind', 'milestone');
                $follow = $followUps->get($t->id)?->first();
                $add($t->plan_id, $t->title, implode('、', $reasons), $names->get($t->owner_id), $follow?->follow_on ?: ($t->forecast_on ?: $t->ends_on),
                    collect($targets)->pluck('title')->prepend($refsText)->filter()->implode('、'),
                    '排程 '.$t->ends_on.'；預估 '.($t->forecast_on ?? '—').'；原始基準 '.($first['ends_on'] ?? '—').($follow ? '；'.$follow->contact.' / '.$follow->next_action.' / '.$names->get($follow->owner_id) : ''), $blocks->isEmpty() ? 1 : 0, null, $gate, $follow?->follow_on);
            }
        }
        if ($tab === 'repairs') {
            foreach ($open->where('process_type', config('implementation.bug_type')) as $issue) {
                $assignment = $s['assignments']->get($issue->id);
                $refs = $impactsByIssue->get($issue->id, collect());
                $planIds = $refs->map(fn ($r) => $s['tasks'][$r->task_id]->plan_id);
                if ($assignment?->decision === 'current') {
                    $planIds->push($assignment->plan_id);
                }
                $planIds = $planIds->unique();
                if ($planIds->isEmpty() || ($selected && ! $planIds->contains($selected))) {
                    continue;
                }
                $blocked = $refs->where('kind', 'blocked')->whereNull('waived_at')->isNotEmpty();
                $delivery = $refs->map(fn ($r) => $s['tasks'][$r->task_id]->title.'（'.($r->waived_at ? '例外放行' : config('implementation.impacts')[$r->kind]).'）')->implode('、');
                $who = in_array($issue->stage, $testStages, true) ? $issue->assignee_test_id : $issue->assignee_dev_id;
                $gate = $refs->contains(fn ($r) => $s['tasks'][$r->task_id]->kind === 'milestone');
                $add($selected ?: $planIds->first(), $issue->issue_no.' '.$issue->title, $statuses->get($issue->status)?->name,
                    $names->get($who), $issue->current_due?->toDateString(), $delivery, $planIds->map(fn ($p) => $plans[$p]->name)->implode('、'), $blocked ? 0 : 1, $issue->status, $gate);
            }
        }
        if ($tab === 'actions') {
            foreach ($s['actions'] as $a) {
                $t = $s['tasks'][$a->task_id];
                $add($t->plan_id, $a->next_action, $a->closed_at ? '已結案' : '待追蹤', $names->get($a->owner_id), $a->follow_on, $t->title,
                    $a->contact.' · '.$a->outcome, $a->closed_at ? 2 : 0, null, $t->kind === 'milestone', $a->closed_at ? null : $a->follow_on);
            }
        }
        if ($tab === 'scope') {
            foreach ($issues as $i) {
                $a = $s['assignments']->get($i->id);
                $origin = $meetingsByIssue->get($i->id, collect());
                if (! $a && ($archived || $s['otherAssignmentIds']->has($i->id) || $origin->isEmpty())) {
                    continue;
                }
                $add($a?->plan_id, $i->issue_no.' '.$i->title, config('implementation.decisions')[$a?->decision ?? 'pending'], null, null,
                    $s['tasks']->get($a?->task_id)?->title, trim($origin->pluck('title')->unique()->implode('、').' '.($a?->scope_added ? '追加 ' : '').$a?->reason));
            }
        }
        if ($tab === 'handover') {
            $owner = $filter['owner'] ?? null;
            foreach ($s['tasks']->whereNull('actual_on') as $t) {
                if (! $owner || $t->owner_id == $owner) {
                    $add($t->plan_id, $t->title, '未完成工作', $names->get($t->owner_id), $t->forecast_on ?: $t->ends_on,
                        $s['phases']->get($t->phase_id)?->name, $t->criterion);
                }
            }
            foreach ($s['actions']->whereNull('closed_at') as $action) {
                if (! $owner || $action->owner_id == $owner) {
                    $t = $s['tasks'][$action->task_id];
                    $add($t->plan_id, $action->next_action, '未結追蹤', $names->get($action->owner_id), $action->follow_on,
                        $t->title, $action->contact, 0, null, $t->kind === 'milestone', $action->follow_on);
                }
            }
        }
        if ($tab === 'load') {
            $this->overlaps($s['tasks'], $plans, $names, $user, $project, $add);
        }
        $rows = $rows->filter(function ($r) use ($filter, $selected, $today) {
            return (! $selected || $r['plan_id'] == $selected)
                && (($filter['tab'] ?? 'repairs') !== 'repairs' || empty($filter['status']) || $r['status_code'] === $filter['status'])
                && (empty($filter['gate']) || $r['gate'])
                && (empty($filter['due']) || ($r['follow_date'] && $r['follow_date'] <= $today))
                && (! filled($filter['q'] ?? null) || mb_stripos(implode(' ', array_intersect_key($r, self::COLUMNS)), $filter['q']) !== false);
        })->sortBy([['priority', 'asc'], ['date', 'asc'], ['title', 'asc']])->values();
        $moves = [];
        if ($selected && $pm && ! $archived) {
            $subset = $s['tasks']->where('plan_id', $selected);
            $moves = $this->calendar->preview($subset, $s['links']->whereIn('task_id', $subset->keys()));
        }

        return $s + compact('pm', 'archived', 'members', 'issues', 'meetings', 'names', 'statuses', 'selected', 'tab', 'today', 'taskInfo', 'rows', 'moves', 'filter');
    }

    private function overlaps(Collection $tasks, Collection $plans, Collection $names, User $user, int $project, callable $add): void
    {
        $local = $tasks->whereNull('actual_on');
        if ($local->isEmpty()) {
            return;
        }
        $others = $this->repo->otherAssignments($local->pluck('owner_id')->unique()->all(), $project,
            $this->projects->projectIdsByUser([$user->id])[$user->id], $local->min('starts_on'), $local->max('ends_on'));
        $all = $local->values()->concat($others)->groupBy('owner_id');
        foreach ($local as $task) {
            $days = $this->calendar->assignments($task);
            foreach ($all[$task->owner_id] as $peer) {
                if ($peer === $task || $peer->starts_on > $task->ends_on || $peer->ends_on < $task->starts_on) {
                    continue;
                }
                $overlap = array_intersect($days, $this->calendar->assignments($peer));
                if (! $overlap) {
                    continue;
                }
                $label = isset($peer->plan_id) ? $plans[$peer->plan_id]->name : ($peer->plan_name ?? '其他專案已有安排');
                $add($task->plan_id, $task->title, '日期重疊', $names->get($task->owner_id), reset($overlap),
                    trim($label.' '.($peer->title ?? '')), implode('、', $overlap));
            }
        }
    }
}
