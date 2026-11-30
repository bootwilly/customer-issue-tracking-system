<?php

use App\Services\Planning\GanttPreview;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $task = fn ($id, $start, $end) => (object) ['id'=>$id, 'title'=>"任務 $id", 'plan_id'=>1, 'owner_id'=>1, 'kind'=>'task',
        'starts_on'=>"2026-12-$start", 'ends_on'=>"2026-12-$end", 'actual_on'=>null, 'forecast_on'=>null];
    $this->state = ['tasks'=>collect([$task(1,'07','09'),$task(2,'11','14'),$task(3,'10','14'),$task(4,'15','15'),$task(5,'16','16')])->keyBy('id'),
        'links'=>collect([[1,2],[1,3],[2,4],[3,4]])->map(fn($pair)=>(object)['predecessor_id'=>$pair[0],'task_id'=>$pair[1]]),
        'baselines'=>collect()];
    $this->preview = fn($date,$selected=[], $root=1) => app(GanttPreview::class)->calculate(1,$this->state,
        ['date'=>$date,'selected'=>$selected,'task_id'=>$root]);
});

it('evaluates both branches before moving their shared milestone once', function () {
    $this->state['tasks'][4]->kind='milestone';
    $result=($this->preview)('2026-12-09',[2,3,4]);
    expect(array_keys($result['moves']))->toBe([1,2,3,4])
        ->and($result['moves'][4])->toBe(['starts_on'=>'2026-12-17','ends_on'=>'2026-12-17'])
        ->and($result['conflict'])->toBeFalse()->and($result['reason_required'])->toBeFalse();
    $early=collect(($this->preview)('2026-12-03')['rows'])->keyBy('id');
    expect($early[2]['old_buffer'])->toBe(1)->and($early[2]['buffer'])->toBe(3)->and($early[4]['changed'])->toBeFalse();
});

it('keeps completed successors and unrelated tasks out of a move', function () {
    $this->state['tasks'][2]->actual_on='2026-12-14';
    expect(fn()=>($this->preview)('2026-12-09',[2]))->toThrow(HttpException::class)
        ->and(fn()=>($this->preview)('2026-12-09',[],2))->toThrow(HttpException::class)
        ->and(fn()=>($this->preview)('2026-12-09',[5]))->toThrow(HttpException::class);
    expect(collect(($this->preview)('2026-12-09')['rows'])->firstWhere('id',2)['changed'])->toBeFalse();
});

it('snaps past a weekend and company holiday unless the task explicitly works that day', function () {
    config(['implementation.calendar'=>['2026-12-14'=>false]]);
    $this->state['tasks'][1]->participation_days='["2026-12-08"]';
    $normal=($this->preview)('2026-12-12')['moves'][1];
    expect($normal['starts_on'])->toBe('2026-12-15')->and($normal['ends_on'])->toBe('2026-12-17')
        ->and(json_decode($normal['participation_days']))->toBe(['2026-12-16']);
    $this->state['tasks'][1]->exception_days='["2026-12-12"]';
    $exception=($this->preview)('2026-12-12')['moves'][1];
    expect($exception['starts_on'])->toBe('2026-12-12')->and($exception['ends_on'])->toBe('2026-12-16');
});
