<?php

namespace App\Services\Planning;

use Carbon\CarbonImmutable;

class GanttPreview
{
    public function __construct(private PlanCalendar $calendar) {}

    public function calculate(int $plan, array $state, array $input): array
    {
        $tasks = $state['tasks']->where('plan_id', $plan);
        $root = (int) $input['task_id'];
        $origin = $tasks->get($root);
        abort_unless($origin, 404);
        abort_if($origin->actual_on, 409, '已完成的任務無法移動。');
        $chosen = array_map('intval', $input['selected'] ?? []);
        $links = $state['links']->whereIn('task_id', $tasks->keys());
        $parents = $links->groupBy('task_id');
        $children = $links->groupBy('predecessor_id');
        // Discover descendants first, then evaluate shared successors only after all affected parents.
        $queue = [$root];
        $depth = [$root => 0];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children->get($queue[$i], collect()) as $link) {
                if (! isset($depth[$link->task_id])) {
                    $depth[$link->task_id] = $depth[$queue[$i]] + 1;
                    $queue[] = $link->task_id;
                }
            }
        }
        abort_if(in_array($root, $chosen, true) || array_diff($chosen, $queue), 422, '連動項目必須是本任務的後項。');
        $base = $state['baselines']->where('plan_id', $plan)->last();
        $baseline = collect($base ? json_decode($base->snapshot, true)['tasks'] : [])->keyBy('id');
        $rows = $moves = $evaluated = [];
        $conflict = $requiresReason = false;
        $remaining = array_flip($queue);
        while ($remaining) {
            $before = count($remaining);
            foreach ($remaining as $id => $_) {
                $task = $tasks[$id];
                $prior = $parents->get($id, collect())->pluck('predecessor_id')->all();
                if (array_intersect($prior, array_keys($remaining))) {
                    continue;
                }
                $oldFinish = $newFinish = null;
                foreach ($prior as $pid) {
                    $parent = $tasks[$pid];
                    $old = $parent->actual_on ?: max($parent->ends_on, $parent->forecast_on ?? '');
                    $oldFinish = max($oldFinish, $old);
                    $newFinish = max($newFinish, $evaluated[$pid] ?? $old);
                }
                $update = [];
                if ($id === $root) {
                    $update = $this->calendar->move($task, $input['date']);
                } elseif (in_array($id, $chosen, true)) {
                    abort_if($task->actual_on, 409, '已完成的後項無法連動。');
                    if ($newFinish >= $task->starts_on) {
                        $update = $this->calendar->move($task, CarbonImmutable::parse($newFinish)->addDay()->toDateString());
                    }
                }
                $start = $update['starts_on'] ?? $task->starts_on;
                $end = $update['ends_on'] ?? $task->ends_on;
                $changed = $start !== $task->starts_on || $end !== $task->ends_on;
                if ($changed) {
                    $moves[$id] = $update;
                    $requiresReason = $requiresReason || ($task->kind === 'milestone' && $baseline->has($id));
                }
                $overlap = ! $task->actual_on && $newFinish !== null && $newFinish >= $start;
                $conflict = $conflict || $overlap;
                $ex = json_decode($task->exception_days ?? '[]', true) ?: [];
                $rows[] = ['id' => $id, 'title' => $task->title, 'owner_id' => $task->owner_id, 'depth' => $depth[$id],
                    'old_start' => $task->starts_on, 'old_end' => $task->ends_on, 'start' => $start, 'end' => $end,
                    'completed' => (bool) $task->actual_on, 'changed' => $changed, 'conflict' => $overlap,
                    'old_buffer' => $oldFinish ? $this->calendar->buffer($oldFinish, $task->starts_on, $ex) : null,
                    'buffer' => $newFinish ? $this->calendar->buffer($newFinish, $start, $ex) : null];
                $evaluated[$id] = $task->actual_on ?: max($end, $task->forecast_on ?? '');
                unset($remaining[$id]);
            }
            abort_if($before === count($remaining), 422, '前置關係不可成環。');
        }

        return ['rows' => $rows, 'moves' => $moves, 'conflict' => $conflict, 'reason_required' => $requiresReason || $conflict];
    }
}
