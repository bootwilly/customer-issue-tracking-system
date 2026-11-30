<?php

namespace App\Repositories;

use App\Models\Issue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ImplementationPlanRepository
{
    private function plans(int $project): Builder
    {
        return DB::table('implementation_plans')->where('project_id', $project);
    }

    public function all(int $project): Collection
    {
        return $this->plans($project)->orderBy('id')->get()->keyBy('id');
    }

    public function members(int $project): Collection
    {
        return DB::table('project_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.project_id', $project)->where('u.user_type', 'internal')->where('u.status', 'active')
            ->orderBy('u.name')->pluck('u.name', 'u.id');
    }

    public function names(array $ids): Collection
    {
        return DB::table('users')->whereIn('id', array_unique(array_filter($ids)))->pluck('name', 'id');
    }

    public function issues(int $project): Collection
    {
        return Issue::where('project_id', $project)->orderBy('issue_no')
            ->get(['id', 'issue_no', 'title', 'status', 'process_type', 'stage', 'assignee_dev_id', 'assignee_test_id', 'created_by', 'current_due'])->keyBy('id');
    }

    public function meetings(int $project): Collection
    {
        return DB::table('meeting_items as i')->join('meetings as m', 'm.id', '=', 'i.meeting_id')
            ->where('m.project_id', $project)->whereNull('m.deleted_at')->whereNotNull('i.issue_id')->select('i.id', 'i.issue_id', 'i.topic', 'm.title')->get()->keyBy('id');
    }

    public function state(int $project, bool $archived = false): array
    {
        return DB::transaction(fn () => $this->readState($project, $archived));
    }

    private function readState(int $project, ?bool $archived = null): array
    {
        $plans = $this->all($project);
        $history = DB::table('plan_archives')->whereIn('plan_id', $plans->keys())->orderByDesc('id')->get();
        $open = $history->whereNull('restored_at')->pluck('plan_id')->flip();
        if ($archived !== null) {
            $plans = $plans->filter(fn ($plan) => $open->has($plan->id) === $archived);
        }
        $ids = $plans->keys();
        $tasks = DB::table('plan_tasks')->whereIn('plan_id', $ids)->orderBy('id')->get()->keyBy('id');
        $taskIds = $tasks->keys();
        $assignments = DB::table('plan_issue_assignments')->whereIn('plan_id', $this->plans($project)->select('id'))->get()->keyBy('issue_id');

        return [
            'archiveHistory' => $history->whereIn('plan_id', $ids), 'archivedIds' => $open,
            'plans' => $plans, 'tasks' => $tasks,
            'phases' => DB::table('plan_phases')->whereIn('plan_id', $ids)->orderBy('id')->get()->keyBy('id'),
            'links' => DB::table('plan_dependencies')->whereIn('task_id', $taskIds)->get(),
            'assignments' => $assignments->whereIn('plan_id', $ids),
            'otherAssignmentIds' => $assignments->whereNotIn('plan_id', $ids)->pluck('issue_id')->flip(),
            'impacts' => DB::table('plan_issue_impacts')->whereIn('task_id', $taskIds)->get(),
            'waivers' => DB::table('plan_waivers')->whereIn('task_id', $taskIds)->orderByDesc('id')->get(),
            'baselines' => DB::table('plan_baselines')->whereIn('plan_id', $ids)->orderBy('version')->get(),
            'actions' => DB::table('plan_actions')->whereIn('task_id', $taskIds)->orderByDesc('id')->get()->keyBy('id'),
        ];
    }

    public function otherAssignments(array $owners, int $project, array $visible, string $start, string $end): Collection
    {
        // Redact titles and identifiers in the query before any rows reach the report.
        $query = DB::table('plan_tasks as t')->join('implementation_plans as p', 'p.id', '=', 't.plan_id')
            ->whereNotExists(fn ($q) => $q->select('a.id')->from('plan_archives as a')
                ->whereColumn('a.plan_id', 'p.id')->whereNull('a.restored_at'))
            ->where('p.project_id', '<>', $project)->whereIn('t.owner_id', $owners)
            ->whereNull('t.actual_on')->where('t.starts_on', '<=', $end)->where('t.ends_on', '>=', $start)
            ->select('t.owner_id', 't.starts_on', 't.ends_on', 't.exception_days', 't.participation_days');
        $public = (clone $query)->whereIn('p.project_id', $visible)->addSelect('p.name as plan_name', 't.title')->get();

        return $public->concat($query->whereNotIn('p.project_id', $visible)->get());
    }

    public function create(int $project, int $actor, string $name, string $requestKey): int
    {
        return DB::transaction(function () use ($project, $actor, $name, $requestKey) {
            DB::table('projects')->where('id', $project)->lockForUpdate()->firstOrFail();
            $existing = $this->plans($project)->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless((int) $existing->created_by === $actor && $existing->name === $name, 409);

                return (int) $existing->id;
            }

            return DB::table('implementation_plans')->insertGetId([
                'project_id' => $project, 'name' => $name, 'created_by' => $actor, 'revision' => 1,
                'request_key' => $requestKey, 'buffer_days' => config('implementation.buffer_days'),
            ]);
        }, 3);
    }

    /** The project lock also serializes transfers of an issue across two plans. */
    public function change(int $project, int $id, int $revision, callable $operation, bool $restore = false): void
    {
        DB::transaction(function () use ($project, $id, $revision, $operation, $restore) {
            DB::table('projects')->where('id', $project)->lockForUpdate()->firstOrFail();
            $plan = $this->plans($project)->where('id', $id)->lockForUpdate()->firstOrFail();
            $archived = DB::table('plan_archives')->where('plan_id', $id)->whereNull('restored_at')->exists();
            abort_if($archived && ! $restore, 409, '計畫已封存，無法儲存。');
            abort_if(! $archived && $restore, 409, '計畫目前未封存。');
            abort_if($revision !== (int) $plan->revision, 409, '計畫已有更新，請重新整理後再送出。');
            $operation($plan, $this->readState($project));
            $this->plans($project)->where('id', $id)->increment('revision');
        }, 3);
    }

    public function scheduleHistory(int $project, int $plan): Collection
    {
        return DB::table('plan_schedule_changes')->where('plan_id', $plan)
            ->whereIn('plan_id', $this->plans($project)->select('id'))->orderByDesc('id')->get();
    }

    public function recordScheduleChange(int $plan, int $actor, ?string $reason, array $rows): void
    {
        DB::table('plan_schedule_changes')->insert(['plan_id' => $plan, 'changed_by' => $actor, 'changed_at' => now(),
            'reason' => $reason, 'changes' => json_encode($rows, JSON_THROW_ON_ERROR)]);
    }

    public function archive(int $id, int $actor): void
    {
        DB::table('plan_archives')->insert(['plan_id' => $id, 'archived_by' => $actor, 'archived_at' => now()]);
    }

    public function restore(int $id, int $actor, string $reason): void
    {
        DB::table('plan_archives')->where('plan_id', $id)->whereNull('restored_at')
            ->update(['restored_by' => $actor, 'restore_reason' => $reason, 'restored_at' => now()]);
    }

    public function addPhase(int $plan, string $name): void
    {
        DB::table('plan_phases')->insert(['plan_id' => $plan, 'name' => $name]);
    }

    public function saveTask(int $plan, ?int $id, array $data): void
    {
        if ($id === null) {
            DB::table('plan_tasks')->insert($data + ['plan_id' => $plan]);
        } else {
            DB::table('plan_tasks')->where('plan_id', $plan)->where('id', $id)->update($data);
        }
    }

    public function assign(int $plan, int $issue, array $data): void
    {
        $old = DB::table('plan_issue_assignments')->where('issue_id', $issue)->value('plan_id');
        DB::table('plan_issue_assignments')->updateOrInsert(['issue_id' => $issue], $data + ['plan_id' => $plan]);
        if ($old && (int) $old !== $plan) {
            DB::table('implementation_plans')->where('id', $old)->increment('revision');
        }
    }

    public function impact(int $task, int $issue, array $data): void
    {
        DB::table('plan_issue_impacts')->updateOrInsert(['task_id' => $task, 'issue_id' => $issue], $data);
    }

    public function dependency(int $task, int $parent): void
    {
        DB::table('plan_dependencies')->updateOrInsert(['task_id' => $task, 'predecessor_id' => $parent], ['predecessor_id' => $parent]);
    }

    public function recordWaiver(array $data): void
    {
        DB::table('plan_waivers')->insert($data);
    }

    public function baseline(array $data): void
    {
        DB::table('plan_baselines')->insert($data);
    }

    public function threshold(int $plan, int $days): void
    {
        DB::table('implementation_plans')->where('id', $plan)->update(['buffer_days' => $days]);
    }

    public function action(array $data): void
    {
        DB::table('plan_actions')->insert($data);
    }

    public function updateAction(int $id, array $data): void
    {
        DB::table('plan_actions')->where('id', $id)->update($data);
    }
}
