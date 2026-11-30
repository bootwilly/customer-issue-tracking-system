<?php

namespace App\Services\Planning;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class PlanCalendar
{
    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'Asia/Taipei')->startOfDay();
    }

    public function working(string $date, array $exceptions = []): bool
    {
        if (in_array($date, $exceptions, true)) {
            return true;
        }
        $company = config('implementation.calendar', []);

        return $company[$date] ?? in_array($this->day($date)->dayOfWeekIso, config('implementation.weekdays'), true);
    }

    public function dates(string $start, string $end, array $exceptions = []): array
    {
        $days = [];
        for ($d = $this->day($start); $d->toDateString() <= $end; $d = $d->addDay()) {
            $date = $d->toDateString();
            if ($this->working($date, $exceptions)) {
                $days[] = $date;
            }
        }

        return $days;
    }

    public function buffer(string $end, string $start, array $exceptions = []): int
    {
        if ($end >= $start) {
            return 0;
        }

        return count($this->dates($this->day($end)->addDay()->toDateString(), $this->day($start)->subDay()->toDateString(), $exceptions));
    }

    public function assignments(object $task): array
    {
        $specific = json_decode($task->participation_days ?? '[]', true) ?: [];

        return $specific ?: $this->dates($task->starts_on, $task->ends_on, json_decode($task->exception_days ?? '[]', true) ?: []);
    }

    public function move(object $task, string $desired): array
    {
        $exceptions = json_decode($task->exception_days ?? '[]', true) ?: [];
        $original = $this->dates($task->starts_on, $task->ends_on, $exceptions);
        $duration = max(1, count($original));
        $day = CarbonImmutable::parse($desired);
        $dates = [];
        while (count($dates) < $duration) {
            $date = $day->toDateString();
            if ($date >= '2200-01-01') {
                throw ValidationException::withMessages(['date' => '排程超出可用日期。']);
            }
            if ($this->working($date, $exceptions)) {
                $dates[] = $date;
            }
            $day = $day->addDay();
        }
        $start = $dates[0];
        $end = end($dates);
        $change = ['starts_on' => $start, 'ends_on' => $end];
        $specific = json_decode($task->participation_days ?? '[]', true) ?: [];
        if ($specific) {
            $change['participation_days'] = json_encode(array_values(array_intersect_key($dates, array_intersect($original, $specific))));
        }
        if ($exceptions) {
            $change['exception_days'] = json_encode(array_values(array_filter($exceptions, fn ($d) => $d >= $start && $d <= $end)));
        }

        return $change;
    }

    /** Topological order ensures a shared successor moves once, after its latest predecessor. */
    public function preview(iterable $tasks, iterable $links): array
    {
        $remaining = collect($tasks)->keyBy('id')->all();
        $parents = collect($links)->groupBy('task_id');
        $finished = [];
        $moves = [];
        while ($remaining) {
            $count = count($remaining);
            foreach ($remaining as $id => $task) {
                $ids = $parents->get($id, collect())->pluck('predecessor_id')->all();
                if (array_diff($ids, array_keys($finished))) {
                    continue;
                }
                $start = $task->starts_on;
                $end = $task->ends_on;
                $latest = $ids ? max(array_map(fn ($p) => $finished[$p], $ids)) : null;
                if (! $task->actual_on && $latest !== null && $latest >= $start) {
                    $change = $this->move($task, $this->day($latest)->addDay()->toDateString());
                    $start = $change['starts_on'];
                    $end = $change['ends_on'];
                    $moves[$id] = $change;
                }
                $finished[$id] = $task->actual_on ?: max($end, $task->forecast_on ?: $end);
                unset($remaining[$id]);
            }
            if (count($remaining) === $count) {
                throw ValidationException::withMessages(['dependency' => '前置關係不可成環，也不能指向其他計畫。']);
            }
        }

        return $moves;
    }
}
