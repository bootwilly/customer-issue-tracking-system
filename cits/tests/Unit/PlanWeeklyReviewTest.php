<?php

use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkflowStatus;
use App\Repositories\EventRepository;
use App\Repositories\ImplementationPlanRepository;
use App\Repositories\ProjectRepository;
use App\Services\AuthService;
use App\Services\NotificationService;
use App\Services\WorkflowService;
use App\Support\CurrentProject;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ViewErrorBag;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    // Run the real controller, report builder, Blade and XLSX writer, with in-memory test doubles at the DAL boundary.
    DB::connection()->beforeExecuting(fn () => throw new RuntimeException('Unexpected database call in offline plan test'));
    $this->withoutMiddleware()->withoutVite();
    view()->share('errors', new ViewErrorBag);
    Gate::before(fn () => false);
    $pm = (new class extends User
    {
        public function can($abilities, $arguments = [])
        {
            return false;
        }
    })->forceFill(['id' => 7, 'name' => '測試 PM', 'account' => 'lead', 'user_type' => 'internal', 'status' => 'active']);
    $project = (new Project)->forceFill(['id' => 11, 'name' => '驗收專案']);
    $this->actingAs($pm)->withSession(['project_id' => 11]);
    $this->mock(CurrentProject::class, function ($m) use ($project) {
        $m->allows('id')->andReturn(11);
        $m->allows('get')->andReturn($project);
    });
    $this->mock(AuthService::class, function ($m) use ($project) {
        $m->allows('projectsFor')->andReturn(collect([$project]));
        $m->allows('idleMinutes')->andReturn(0);
    });
    $this->mock(NotificationService::class)->allows('unreadCount')->andReturn(0);
    $projects = $this->mock(ProjectRepository::class);
    $projects->allows('isMember')->andReturnUsing(fn ($p, $u) => $p === 11 && $u === 7);
    $projects->allows('roleNames')->andReturn(['internal_pm']);
    $projects->allows('projectIdsByUser')->andReturn([7 => [11]]);
    $statuses = collect(['doing' => (new WorkflowStatus)->forceFill(['code' => 'doing', 'name' => '開發中', 'is_terminal' => false]),
        'done' => (new WorkflowStatus)->forceFill(['code' => 'done', 'name' => '已發版', 'is_terminal' => true, 'is_released' => true])]);
    $wf = $this->mock(WorkflowService::class);
    $wf->allows('statusMap')->andReturn($statuses);
    $wf->allows('lookupValue')->andReturnUsing(fn ($cat, $key) => strtoupper($key));
    $this->mock(EventRepository::class)->allows('log');
    $this->items = collect(range(1, 32))->mapWithKeys(function ($id) {
        return [$id => (new Issue)->forceFill(['id' => $id, 'issue_no' => sprintf('P-%03d', $id), 'title' => $id <= 30 ? '領料問題' : '其他問題', 'status' => 'doing', 'stage' => 'DEV', 'assignee_dev_id' => 7, 'process_type' => 'bug'])];
    });
    $this->state = collect(['otherAssignmentIds', 'archiveHistory', 'links', 'actions', 'baselines', 'impacts', 'waivers'])->mapWithKeys(fn ($key) => [$key => collect()])->all();
    $this->state['plans'] = collect([1 => (object) ['id' => 1, 'name' => '一期', 'buffer_days' => 1, 'revision' => 1]]);
    $this->state['phases'] = collect([2 => (object) ['id' => 2, 'name' => '驗證', 'plan_id' => 1]]);
    $this->state['tasks'] = collect([3 => (object) ['id' => 3, 'phase_id' => 2, 'plan_id' => 1, 'owner_id' => 7, 'title' => '現場簽認', 'kind' => 'milestone', 'starts_on' => '2026-06-12', 'ends_on' => '2026-06-12', 'actual_on' => null, 'criterion' => '簽認', 'forecast_on' => null, 'risk_note' => null, 'exception_days' => null, 'participation_days' => null]]);
    $this->state['assignments'] = $this->items->map(fn ($i) => (object) ['issue_id' => $i->id, 'plan_id' => 1, 'decision' => 'current', 'task_id' => null, 'scope_added' => false, 'reason' => null]);
    $this->state['impacts'] = collect([(object) ['issue_id' => 30, 'task_id' => 3, 'kind' => 'blocked', 'waived_at' => null, 'waived_by' => null, 'waiver_reason' => null]]);
    $repo = $this->mock(ImplementationPlanRepository::class);
    $repo->allows('scheduleHistory')->andReturn(collect());
    $repo->allows('state')->andReturnUsing(fn () => $this->state);
    $repo->allows('issues')->andReturn($this->items);
    $repo->allows('names')->andReturn(collect([7 => '測試 PM']));
    $repo->allows('members')->andReturn(collect([7 => '測試 PM']));
    $repo->allows('meetings')->andReturn(collect());
    $repo->allows('otherAssignments')->andReturn(collect([(object) ['owner_id' => 7, 'starts_on' => '2026-06-12', 'ends_on' => '2026-06-12', 'exception_days' => null, 'participation_days' => null]]));
});

it('T01 renders authorized project plan forms but denies another user including export', function () {
    $this->get(route('plans.index', ['plan' => 1]))->assertOk()->assertSeeText('核定基準')->assertSeeText('新增階段');
    $this->actingAs((new User)->forceFill(['id' => 8, 'user_type' => 'internal', 'status' => 'active']));
    $this->get(route('plans.index'))->assertForbidden();
    $this->get(route('plans.export'))->assertForbidden();
    $this->actingAs((new User)->forceFill(['id' => 7, 'user_type' => 'client', 'status' => 'active']));
    $this->get(route('plans.index'))->assertForbidden();
    $this->get(route('plans.export'))->assertForbidden();
});

it('T03 T08 puts blocking bugs first and keeps one row across primary and impact links', function () {
    $this->get(route('plans.index', ['plan' => 1, 'gate' => 1]))
        ->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1 && str_contains($r[0]['title'], 'P-030') && str_contains($r[0]['delivery'], '阻塞'));
    $this->state['impacts'][0]->waived_at = '2026-06-11';
    $this->get(route('plans.index', ['plan' => 1, 'q' => 'P-030']))->assertViewHas('rows', fn ($r) => $r->total() === 1 && str_contains($r[0]['delivery'], '例外放行'));
});

it('T03 counts a bug once in the project view when another plan is affected', function () {
    $next = clone $this->state['plans'][1];
    $next->id = 2;
    $next->name = '二期';
    $this->state['plans']->put(2, $next);
    $task = clone $this->state['tasks'][3];
    $task->id = 4;
    $task->plan_id = 2;
    $task->title = '二期上線';
    $this->state['tasks']->put(4, $task);
    $impact = clone $this->state['impacts'][0];
    $impact->task_id = 4;
    $impact->kind = 'affected';
    $this->state['impacts']->push($impact);
    foreach ([[], ['plan' => 2]] as $filter) {
        $this->get(route('plans.index', ['q' => 'P-030'] + $filter))->assertOk()
            ->assertViewHas('rows', fn ($r) => $r->total() === 1 && str_contains($r[0]['delivery'], '二期上線（受影響）'));
    }
});

it('T06 applies the inclusive buffer threshold and returns the open coordination action due today', function () {
    $this->travelTo(Carbon::parse('2026-06-08 10:00', 'Asia/Taipei'));
    $predecessor = $this->state['tasks'][3];
    $predecessor->starts_on = $predecessor->ends_on = '2026-06-10';
    $next = clone $predecessor;
    $next->id = 4;
    $next->starts_on = $next->ends_on = '2026-06-12';
    $this->state['tasks']->put(4, $next);
    $this->state['links'] = collect([(object) ['task_id' => 4, 'predecessor_id' => 3]]);
    $this->state['impacts'] = collect();
    $this->state['actions'] = collect([(object) ['id' => 5, 'task_id' => 3, 'owner_id' => 7, 'follow_on' => '2026-06-08', 'closed_at' => null, 'contact' => '現場', 'next_action' => '請確認進廠']]);
    $url = route('plans.index', ['tab' => 'risk', 'due' => 1, 'gate' => 1]);
    $this->get($url)->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1 && str_contains($r[0]['status'], '緩衝剩 1') && str_contains($r[0]['detail'], '請確認進廠'));
    $next->starts_on = $next->ends_on = '2026-06-15';
    $this->get($url)->assertViewHas('rows', fn ($r) => $r->total() === 0);
    $this->state['plans'][1]->buffer_days = 2;
    $this->get($url)->assertViewHas('rows', fn ($r) => $r->total() === 1);
});

it('projects the latest per-plan baseline, predecessor and blocker into the schedule view', function () {
    $next = clone $this->state['tasks'][3];
    $next->id = 4;
    $next->title = '後續交付';
    $this->state['tasks']->put(4, $next);
    $this->state['links'] = collect([(object) ['task_id' => 4, 'predecessor_id' => 3]]);
    foreach (['2026-06-08', '2026-06-10'] as $index => $start) {
        $this->state['baselines']->push((object) ['plan_id' => 1, 'version' => $index + 1, 'published_by' => 7,
            'snapshot' => json_encode(['tasks' => [['id' => 3, 'starts_on' => $start, 'ends_on' => $start]]])]);
    }
    $response = $this->get(route('plans.index', ['plan' => 1, 'view' => 'schedule']))->assertOk()
        ->assertSee('data-plan-schedule', false)->assertDontSee('儲存分診');
    preg_match('~<script type="application/json" data-schedule-data>(.*?)</script>~s', $response->getContent(), $match);
    $chart = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    expect($chart['edges'])->toBe([[3, 4]])
        ->and($chart['groups'][0]['items'][0]['baselineStart'])->toBe('2026-06-10')
        ->and($chart['groups'][0]['items'][0]['baselineEnd'])->toBe('2026-06-10')
        ->and($chart['groups'][0]['items'][0]['blocks'][0])->toContain('P-030', '開發中', '測試 PM')
        ->and($chart['groups'][0]['items'][1]['baselineEnd'])->toBeNull();
});

it('T07 displays a masked external commitment only on its actual overlap dates', function () {
    $this->get(route('plans.index', ['tab' => 'load']))->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1 && $r[0]['delivery'] === '其他專案已有安排' && $r[0]['detail'] === '2026-06-12');
});

it('T09 exports all thirty matching issues even from page two and reads back the actual XLSX', function () {
    $params = ['plan' => 1, 'q' => '領料問題', 'status' => 'doing', 'page' => 2];
    $this->get(route('plans.index', $params))->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 30 && $r->count() === 10);
    $response = $this->get(route('plans.export', $params))->assertOk();
    $path = $response->baseResponse->getFile()->getPathname();
    $reader = new Reader;
    $reader->open($path);
    $titles = [];
    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $i => $row) {
                if ($i > 1) {
                    $titles[] = $row->toArray()[1];
                }
            }
            break;
        }
    } finally {
        $reader->close();
        if (is_file($path)) {
            unlink($path);
        }
    }
    $expected = $this->items->take(30)->map(fn ($i) => $i->issue_no.' '.$i->title)->values()->all();
    expect($titles)->toHaveCount(30)->and($titles[0])->toStartWith('P-030')->and($titles)->toEqualCanonicalizing($expected);
});
