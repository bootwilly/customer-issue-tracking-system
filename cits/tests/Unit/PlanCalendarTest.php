<?php

use App\Services\Planning\PlanCalendar;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

function scheduledPlanTask(int $id, string $start, string $end, array $extra = []): object
{
    return (object) ($extra + ['id' => $id, 'starts_on' => $start, 'ends_on' => $end, 'actual_on' => null, 'forecast_on' => null]);
}

it('T06 counts strict working-day buffers, makes company overrides and task exceptions local', function () {
    $c = new PlanCalendar;
    expect($c->buffer('2026-06-10', '2026-06-11'))->toBe(0)
        ->and($c->buffer('2026-06-10', '2026-06-12'))->toBe(1)
        ->and($c->buffer('2026-06-10', '2026-06-15'))->toBe(2)
        ->and($c->working('2026-06-13', ['2026-06-13']))->toBeTrue()
        ->and($c->working('2026-06-13'))->toBeFalse();
    config(['implementation.calendar' => ['2026-06-11' => false, '2026-06-13' => true]]);
    expect($c->buffer('2026-06-10', '2026-06-15'))->toBe(2);
});

it('T06 previews a dependency chain across a weekend without mutating source dates and rejects cycles', function () {
    $tasks = [scheduledPlanTask(1, '2026-06-10', '2026-06-10', ['forecast_on' => '2026-06-12']),
        scheduledPlanTask(2, '2026-06-11', '2026-06-12'), scheduledPlanTask(3, '2026-06-15', '2026-06-15')];
    $links = [(object) ['task_id' => 2, 'predecessor_id' => 1], (object) ['task_id' => 3, 'predecessor_id' => 2]];
    $c = new PlanCalendar;
    expect($c->preview($tasks, $links))->toBe([2 => ['starts_on' => '2026-06-15', 'ends_on' => '2026-06-16'], 3 => ['starts_on' => '2026-06-17', 'ends_on' => '2026-06-17']])
        ->and($tasks[1]->starts_on)->toBe('2026-06-11');
    $links[] = (object) ['task_id' => 1, 'predecessor_id' => 3];
    expect(fn () => $c->preview($tasks, $links))->toThrow(ValidationException::class);
});

it('T06 previews revised named participation dates before a PM applies a move', function () {
    $tasks = [scheduledPlanTask(1, '2026-06-09', '2026-06-09', ['forecast_on' => '2026-06-12']),
        scheduledPlanTask(2, '2026-06-10', '2026-06-12', ['participation_days' => '["2026-06-11"]'])];
    $moves = (new PlanCalendar)->preview($tasks, [(object) ['task_id' => 2, 'predecessor_id' => 1]]);
    expect($moves[2]['starts_on'])->toBe('2026-06-15')->and($moves[2]['ends_on'])->toBe('2026-06-17')
        ->and(json_decode($moves[2]['participation_days'], true))->toBe(['2026-06-16'])
        ->and($tasks[1]->participation_days)->toBe('["2026-06-11"]');
});

it('T07 limits load to named participation days including approved exception dates', function () {
    $c = new PlanCalendar;
    $week = scheduledPlanTask(1, '2026-06-08', '2026-06-13', ['exception_days' => '["2026-06-13"]']);
    expect($c->assignments($week))->toHaveCount(6);
    $week->participation_days = '["2026-06-10","2026-06-13"]';
    expect($c->assignments($week))->toBe(['2026-06-10', '2026-06-13']);
});
