<?php

use App\Models\User;
use App\Repositories\ImplementationPlanRepository;
use App\Repositories\ProjectRepository;
use App\Services\Planning\ImplementationPlanService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    DB::connection()->beforeExecuting(fn () => throw new RuntimeException('Unexpected database call'));
    $this->pm = (new User)->forceFill(['id' => 7, 'status' => 'active', 'user_type' => 'internal']);
    $this->successor = (new User)->forceFill(['id' => 8, 'status' => 'active', 'user_type' => 'internal']);
    $this->owner = (new User)->forceFill(['id' => 9, 'status' => 'active', 'user_type' => 'internal']);
    $projects = $this->mock(ProjectRepository::class);
    $projects->allows('isMember')->andReturn(true);
    $projects->allows('roleNames')->andReturnUsing(fn ($u) => $u->id === 9 ? [] : ['internal_pm']);
    $this->repo = $this->mock(ImplementationPlanRepository::class);
    $this->repo->allows('members')->andReturn(collect([7 => '前任', 8 => '接任', 9 => '主責']));
    $this->repo->allows('meetings')->andReturn(collect([45 => (object) ['issue_id' => 4]]));
    $this->repo->allows('issues')->andReturn(collect([4 => (object) ['id' => 4, 'issue_no' => 'PL-4', 'status' => 'open']]));
    $this->mock(WorkflowService::class)->allows('statusMap')->andReturn(collect(['open' => (object) ['is_terminal' => false]]));
    $this->task = (object) ['id' => 3, 'plan_id' => 1, 'phase_id' => 2, 'kind' => 'milestone', 'owner_id' => 9, 'title' => '簽核', 'starts_on' => '2026-06-10', 'ends_on' => '2026-06-10',
        'forecast_on' => null, 'actual_on' => null, 'criterion' => '現場簽認', 'participation_days' => null];
    $this->plan = (object) ['id' => 1, 'revision' => 1];
    $this->state = ['archivedIds' => collect(), 'phases' => collect([2 => (object) ['id' => 2, 'plan_id' => 1, 'name' => '驗證']]), 'tasks' => collect([3 => $this->task]),
        'actions' => collect([5 => (object) ['id' => 5, 'owner_id' => 7, 'task_id' => 3, 'closed_at' => null]]), 'impacts' => collect(), 'assignments' => collect(), 'links' => collect(), 'baselines' => collect()];
    $this->repo->allows('change')->andReturnUsing(function ($project, $id, $revision, $operation) {
        abort_unless($id === 1 && $revision === $this->plan->revision, 409);
        $operation($this->plan, $this->state);
        $this->plan->revision++;
    });
    $this->svc = app(ImplementationPlanService::class);
    $this->submit = fn ($op, $data, $user = null) => $this->svc->change($user ?? $this->pm, 11, 1, $op, $data + ['revision' => $this->plan->revision]);
});

it('T01 allows only a project PM to create plans', function () {
    $key = (string) Str::uuid();
    $this->repo->expects('create')->with(11, 7, '一期', $key)->andReturn(1);
    expect($this->svc->create($this->pm, 11, '一期', $key))->toBe(1);
    expect(fn () => $this->svc->create($this->owner, 11, '二期', $key))->toThrow(HttpException::class);
});

it('T02 lets the successor take follow-ups but prevents the inactive previous PM from making changes', function () {
    $this->pm->status = 'inactive';
    expect(fn () => ($this->submit)('action_owner', ['action_id' => 5, 'owner_id' => 8]))->toThrow(HttpException::class);
    $this->repo->expects('updateAction')->with(5, ['owner_id' => 8]);
    ($this->submit)('action_owner', ['action_id' => 5, 'owner_id' => 8], $this->successor);
});

it('T03 keeps owner acceptance separate from linked issue progress, including a task without issues', function () {
    $this->repo->expects('saveTask')->with(1, 3, ['actual_on' => '2026-06-11']);
    expect(fn () => ($this->submit)('report', ['task_id' => 3, 'actual_on' => '2026-06-11']))->toThrow(HttpException::class);
    ($this->submit)('report', ['task_id' => 3, 'actual_on' => '2026-06-11'], $this->owner);
});

it('T04 retains meeting origin, separates current scope from additions and leaves deferred items unscheduled', function () {
    $this->task->kind = 'task';
    $base = ['issue_id' => 4, 'task_id' => 3, 'meeting_item_id' => 45, 'reason' => '會議確認', 'scope_added' => 1];
    $received = [];
    $this->repo->expects('assign')->times(3)->andReturnUsing(function ($plan, $issue, $data) use (&$received) {
        $received[] = $data;
    });
    ($this->submit)('assign', ['decision' => 'current', 'scope_added' => 0] + $base);
    ($this->submit)('assign', ['decision' => 'current'] + $base);
    ($this->submit)('assign', ['decision' => 'later'] + $base);
    expect(array_column($received, 'scope_added'))->toBe([false, true, false])->and(array_column($received, 'task_id'))->toBe([3, 3, null])
        ->and(array_column($received, 'meeting_item_id'))->toBe([45, 45, 45]);
    expect(fn () => ($this->submit)('assign', ['decision' => 'current', 'reason' => ''] + $base))->toThrow(ValidationException::class);
});

it('T05 preserves two snapshots and reasons across a forecast and a PM schedule change', function () {
    $history = [];
    $this->repo->expects('baseline')->twice()->andReturnUsing(function ($data) use (&$history) {
        $history[] = $data;
        $this->state['baselines']->push((object) $data);
    });
    $this->repo->expects('saveTask')->twice()->andReturnUsing(function ($id, $task, $data) {
        foreach ($data as $key => $v) {
            $this->task->$key = $v;
        }
    });
    ($this->submit)('baseline', ['reason' => '首次核定']);
    ($this->submit)('report', ['task_id' => 3, 'forecast_on' => '2026-06-12'], $this->owner);
    expect($this->task->ends_on)->toBe('2026-06-10');
    expect(fn () => ($this->submit)('baseline', ['reason' => '只更新預估']))->toThrow(ValidationException::class);
    ($this->submit)('task', ['task_id' => 3, 'phase_id' => 2, 'kind' => 'milestone', 'owner_id' => 9, 'title' => '簽核', 'starts_on' => '2026-06-15', 'ends_on' => '2026-06-15', 'criterion' => '簽認']);
    ($this->submit)('baseline', ['reason' => '新增交付']);
    expect(array_column($history, 'version'))->toBe([1, 2])->and(array_column($history, 'reason'))->toBe(['首次核定', '新增交付'])
        ->and(json_decode($history[0]['snapshot'])->tasks[0]->ends_on)->toBe('2026-06-10')->and(json_decode($history[1]['snapshot'])->tasks[0]->ends_on)->toBe('2026-06-15');
});

it('T08 prevents completion with an open blocker and reserves waiver authority to a project PM', function () {
    $this->state['impacts']->push((object) ['task_id' => 3, 'issue_id' => 4, 'kind' => 'blocked', 'waived_at' => null]);
    expect(fn () => ($this->submit)('report', ['task_id' => 3, 'actual_on' => '2026-06-10'], $this->owner))->toThrow(ValidationException::class);
    $data = ['task_id' => 3, 'issue_id' => 4, 'reason' => '人工核對至週五'];
    expect(fn () => ($this->submit)('waive', $data, $this->owner))->toThrow(HttpException::class);
    $this->repo->expects('impact')->withArgs(fn ($task, $issue, $fields) => $task === 3 && $issue === 4 && $fields['waived_by'] === 7 && filled($fields['waiver_reason']));
    $this->repo->expects('recordWaiver')->withArgs(fn ($row) => $row['issue_no'] === 'PL-4' && $row['approved_by'] === 7);
    ($this->submit)('waive', $data);
});

it('T10 rehearsal captures a follow-up owner, due date and result', function () {
    $data = ['task_id' => 3, 'contact' => '現場窗口', 'owner_id' => 7, 'next_action' => '確認簽認窗口', 'follow_on' => '2026-06-12'];
    $this->repo->expects('action')->withArgs(fn ($row) => $row['follow_on'] === '2026-06-12' && $row['recorded_by'] === 7 && $row['owner_id'] === 7);
    ($this->submit)('action', $data);
    $this->repo->expects('updateAction')->withArgs(fn ($id, $row) => $id === 5 && $row['outcome'] === '已確認' && filled($row['closed_at']));
    ($this->submit)('action_result', ['action_id' => 5, 'outcome' => '已確認']);
});
