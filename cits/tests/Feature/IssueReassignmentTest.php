<?php

use App\Models\ActivityEvent;
use App\Models\Issue;
use App\Models\IssueCloseTask;
use App\Models\Project;
use App\Models\User;
use App\Repositories\WatchRepository;
use App\Services\IssueCloseService;
use App\Services\IssueDispatchService;
use App\Services\IssueService;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->p = Project::create(['code' => 'RA', 'name' => '改派', 'ticket_prefix' => 'RA']);
    $this->member = function ($name, $role, $type = 'internal', $project = null) {
        $project ??= $this->p;
        $user = User::create(['account' => $name, 'name' => $name, 'email' => $name.'@example.test',
            'password' => 'abcdef', 'status' => 'active', 'user_type' => $type]);
        $project->members()->attach($user->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($project->id);
        $user->assignRole($role);

        return $user->fresh();
    };
    $this->pm = ($this->member)('pm-owner', 'internal_pm');
    $this->dev = ($this->member)('dev-original', 'dev');
    $this->dev2 = ($this->member)('dev-next', 'dev');
    $this->test = ($this->member)('test-original', 'test');
    $this->test2 = ($this->member)('test-next', 'test');
    $this->svc = app(IssueService::class);
    $this->i = $this->svc->createInternal($this->pm, $this->p->id, 'pm', ['title' => 'assignment-item', 'content_html' => 'work', 'severity' => 3]);
    $this->svc->transition($this->pm, $this->i->id, $this->p->id, 'dev_todo', ['assignee_dev_id' => $this->dev->id]);
    $this->svc->transition($this->dev, $this->i->id, $this->p->id, 'dev_doing', ['planned_due' => '2026-12-21']);
    $this->as = fn ($user) => $this->actingAs($user)->withSession(['project_id' => $this->p->id]);
    $this->change = fn ($role, $old, $new, $extra = [], $actor = null) => ($this->as)($actor ?? $this->pm)->post(
        route('issues.reassign', $this->i->id), $extra + ['role' => $role, 'previous_id' => $old?->id, 'user_id' => $new->id, 'reason' => '人員輪休交接']);
    $this->board = fn ($user, $tab) => ($this->as)($user)->get(route('workbench', ['tab' => $tab]))->assertOk();
    $this->handoff = function () {
        $pkg = $this->svc->createPackage($this->dev, $this->p->id, '交接版');
        $this->svc->transition($this->dev, $this->i->id, $this->p->id, 'test_pending', ['package_id' => $pkg, 'assignee_test_id' => $this->test->id]);

        return $pkg;
    };
});

it('moves current work and schedules and records one reason with both people and the actor', function () {
    $this->travel(2)->hours();
    $dispatch = app(IssueDispatchService::class);
    $original = $dispatch->devTimes($this->p->id, [$this->i->id])->get($this->i->id);
    expect($original)->not->toBeNull();
    ($this->as)($this->pm)->get(route('issues.show', $this->i))->assertSeeText('改派 DEV');
    ($this->as)($this->dev)->get(route('issues.show', $this->i))->assertDontSeeText('改派 DEV');
    ($this->change)('dev', $this->dev, $this->dev2)->assertSessionHas('ok');
    foreach (['todo', 'schedule'] as $tab) {
        ($this->board)($this->dev, $tab)->assertDontSeeText('assignment-item');
        ($this->board)($this->dev2, $tab)->assertSeeText('assignment-item');
    }
    expect($dispatch->devTimes($this->p->id, [$this->i->id])->get($this->i->id))->toBe($original)
        ->and($this->i->refresh()->status)->toBe('dev_doing')->and($this->i->current_due->toDateString())->toBe('2026-12-21');
    $event = ActivityEvent::where('event_type', 'assignee_changed')->sole();
    expect($event->actor_id)->toBe($this->pm->id)->and($event->payload['previous_id'])->toBe($this->dev->id)
        ->and($event->payload['next_id'])->toBe($this->dev2->id)->and($event->payload['reason'])->toBe('人員輪休交接');
    foreach ([$this->dev, $this->dev2] as $user) {
        expect(DB::table('user_notifications')->where('user_id', $user->id)->where('title', 'like', '%負責人已變更')->count())->toBe(1);
    }
    $audit = ($this->member)('auditor', 'project_admin');
    foreach ([[$this->pm, route('issues.show', $this->i)], [$audit, route('padmin.events')]] as [$user, $url]) {
        ($this->as)($user)->get($url)->assertOk()->assertSeeText('改派負責人')->assertSeeText('dev-original → dev-next')->assertSeeText('人員輪休交接');
    }
    ($this->change)('dev', $this->dev, $this->dev2)->assertSessionHas('err');
    expect(ActivityEvent::where('event_type', 'assignee_changed')->count())->toBe(1);
});

it('keeps a future tester off the active board until handoff and preserves a later test handoff date', function () {
    ($this->change)('test', null, $this->test)->assertSessionHas('ok');
    ($this->change)('test', $this->test, $this->test2)->assertSessionHas('ok');
    ($this->board)($this->test2, 'todo')->assertDontSeeText('assignment-item');
    $pkg = $this->svc->createPackage($this->dev, $this->p->id, 'v2');
    $this->svc->transition($this->dev, $this->i->id, $this->p->id, 'test_pending', ['package_id' => $pkg]);
    $this->svc->transition($this->test2, $this->i->id, $this->p->id, 'test_scheduled', ['test_scheduled_at' => '2026-12-25']);
    $dispatch = app(IssueDispatchService::class);
    $original = $dispatch->test($this->p->id, [$this->i->id])->get($this->i->id);
    expect($original['dispatch_source'])->toBe('開發');
    $this->travel(3)->minutes();
    ($this->change)('test', $this->test2, $this->test)->assertSessionHas('ok');
    expect($dispatch->test($this->p->id, [$this->i->id])->get($this->i->id))->toBe($original)
        ->and($this->i->refresh()->package_id)->toBe($pkg)->and($this->i->status)->toBe('test_scheduled');
    foreach (['todo', 'schedule'] as $tab) {
        ($this->board)($this->test, $tab)->assertSeeText('assignment-item');
        ($this->board)($this->test2, $tab)->assertDontSeeText('assignment-item');
    }
});

it('only transfers a pending task in the current closure round', function () {
    ($this->handoff)();
    $close = app(IssueCloseService::class);
    $close->request($this->pm, $this->p->id, $this->i->id, 'closed_pm', '不用繼續', null);
    $dev = IssueCloseTask::where('issue_id', $this->i->id)->where('role', 'dev')->sole();
    $test = IssueCloseTask::where('issue_id', $this->i->id)->where('role', 'test')->sole();
    $close->finishTask($this->dev, $this->p->id, $dev->id, '已交接', $this->i->id);
    ($this->as)($this->pm)->get(route('issues.show', $this->i))->assertDontSeeText('改派 DEV')->assertSeeText('改派 Test');
    ($this->change)('dev', $this->dev, $this->dev2, ['task_id' => $dev->id])->assertSessionHas('err');
    ($this->change)('test', $this->test, $this->test2)->assertSessionHas('err');
    ($this->change)('test', $this->test, $this->test2, ['task_id' => $test->id])->assertSessionHas('ok');
    expect($test->refresh()->user_id)->toBe($this->test2->id)->and($this->i->refresh()->assignee_test_id)->toBe($this->test->id)
        ->and($dev->refresh()->done_by)->toBe($this->dev->id)->and($dev->note)->toBe('已交接');
    ($this->board)($this->test, 'todo')->assertDontSeeText('assignment-item');
    ($this->board)($this->test2, 'todo')->assertSeeText('assignment-item');
    ($this->as)($this->test)->post(route('issues.close-tasks.finish', [$this->i, $test]), ['note' => '舊承辦'])->assertSessionHas('err');
    ($this->as)($this->test2)->post(route('issues.close-tasks.finish', [$this->i, $test]), ['note' => '新承辦完成'])->assertSessionHas('ok');
    ($this->change)('test', $this->test2, $this->test, ['task_id' => $test->id])->assertSessionHas('err');
    expect($this->i->refresh()->status)->toBe('closed_pm')->and($test->refresh()->done_by)->toBe($this->test2->id);
});

it('rejects invalid roles, recipients, reasons, project scope and unauthorized callers without side effects', function () {
    $foreign = Project::create(['code' => 'RB', 'name' => 'Other', 'ticket_prefix' => 'RB']);
    $outside = ($this->member)('outside', 'dev', 'internal', $foreign);
    $client = ($this->member)('client-dev', 'dev', 'client');
    $disabled = ($this->member)('disabled-dev', 'dev');
    $disabled->update(['status' => 'disabled']);
    foreach ([$outside, $client, $disabled, $this->test, $this->dev] as $target) {
        ($this->change)('dev', $this->dev, $target)->assertSessionHas('err');
    }
    ($this->change)('release', $this->dev, $this->dev2)->assertSessionHas('err');
    ($this->change)('dev', $this->dev, $this->dev2, ['reason' => '   '])->assertSessionHasErrors('reason');
    ($this->change)('dev', $this->dev, $this->dev2, [], $this->dev)->assertForbidden();
    $otherPm = ($this->member)('other-pm', 'internal_pm', 'internal', $foreign);
    $this->actingAs($otherPm)->withSession(['project_id' => $foreign->id])->post(route('issues.reassign', $this->i), [
        'role' => 'dev', 'previous_id' => $this->dev->id, 'user_id' => $outside->id, 'reason' => '跨專案',
    ])->assertSessionHas('err');
    expect($this->i->refresh()->assignee_dev_id)->toBe($this->dev->id)
        ->and(ActivityEvent::where('event_type', 'assignee_changed')->count())->toBe(0)
        ->and(DB::table('user_notifications')->where('title', 'like', '%負責人已變更')->count())->toBe(0);
});

it('rejects an old closure form after withdrawal and a new round', function () {
    ($this->handoff)();
    $close = app(IssueCloseService::class);
    $close->request($this->pm, $this->p->id, $this->i->id, 'closed_pm', '第一次結案', null);
    $old = IssueCloseTask::where('issue_id', $this->i->id)->where('role', 'test')->sole();
    $close->withdraw($this->pm, $this->p->id, $this->i->id);
    ($this->change)('test', $this->test, $this->test2, ['task_id' => $old->id])->assertSessionHas('err');
    $close->request($this->pm, $this->p->id, $this->i->id, 'closed_pm', '第二次結案', null);
    ($this->change)('test', $this->test, $this->test2, ['task_id' => $old->id])->assertSessionHas('err');
    expect($old->refresh()->status)->toBe('void')->and($old->user_id)->toBe($this->test->id)
        ->and(IssueCloseTask::where('issue_id', $this->i->id)->where('role', 'test')->where('round', 2)->sole()->user_id)->toBe($this->test->id);
});

it('moves selected work across pages, skips a race, groups audit and filters each notification receipt', function () {
    $this->i->refresh();
    $ids = [$this->i->id];
    for ($n = 2; $n <= 23; $n++) {
        $i = $this->i->replicate();
        $i->issue_no = 'RA-X-'.$n;
        $i->save();
        $ids[] = $i->id;
    }
    $pm = ($this->as)($this->pm);
    foreach (['issues', 'close'] as $scope) {
        $pm->get(route('pm.index', ['itab' => $scope]))->assertOk()->assertSee(route('pm.handovers.index', compact('scope')));
    }
    $args = ['scope' => 'issues', 'role' => 'dev', 'owner' => $this->dev->id];
    $list = $pm->get(route('pm.handovers.index', $args))->assertOk()->assertSeeText('選取全部符合的 23 張');
    $body = ['token' => $list->viewData('token'), 'next' => $this->dev2->id, 'selected' => json_encode([$ids[0], $ids[20], $ids[22]]), 'reason' => '跨頁交接'];
    $pm->post(route('pm.handovers.preview'), ['selected' => '[999999]'] + $body)->assertSessionHas('err');
    $preview = $pm->post(route('pm.handovers.preview'), $body)->assertOk()->assertSeeText('共 3 張')->assertSeeText('RA-X-23')->assertDontSeeText('RA-X-22');
    $token = $preview->viewData('token');
    app(WatchRepository::class)->add('issue', $ids[0], $this->test->id);
    Issue::findOrFail($ids[20])->update(['assignee_dev_id' => $this->pm->id]);
    $this->travel(5)->minutes();
    $dispatch = app(IssueDispatchService::class);
    $original = $dispatch->devTimes($this->p->id, [$ids[0]])->get($ids[0]);
    $result = $pm->post(route('pm.handovers.confirm'), compact('token'))->assertRedirect();
    $url = $result->headers->get('Location');
    $pm->get($url)->assertOk()->assertSeeText('成功 2 張')->assertSeeText('略過 1 張')->assertSeeText('負責人已變更')->assertSeeText('RA-X-21');
    expect($dispatch->devTimes($this->p->id, [$ids[0]])->get($ids[0]))->toBe($original)
        ->and(Issue::find($ids[1])->assignee_dev_id)->toBe($this->dev->id)
        ->and(Issue::find($ids[20])->assignee_dev_id)->toBe($this->pm->id)
        ->and(Issue::find($ids[22])->assignee_dev_id)->toBe($this->dev2->id);
    $pm->post(route('pm.handovers.confirm'), compact('token'))->assertRedirect($url);
    expect(ActivityEvent::where('subject_type', 'handover')->count())->toBe(1)
        ->and(ActivityEvent::where(['subject_type' => 'issue', 'event_type' => 'assignee_changed'])->count())->toBe(2);
    $audit = ($this->member)('bulk-auditor', 'project_admin');
    ($this->as)($audit)->get(route('padmin.events'))->assertSeeText('批次改派')->assertSeeText('跨頁交接')->assertSeeText('RA-X-23')->assertDontSeeText('RA-X-21');
    ($this->as)($this->pm)->get(route('issues.show', $this->i))->assertSeeText('跨頁交接');
    $notes = DB::table('user_notifications')->where('title', 'like', '%批次改派%')->get();
    expect($notes->count())->toBe(3)->and($notes->pluck('user_id')->unique()->count())->toBe(3);
    ($this->as)($this->test)->get($url)->assertSeeText('成功 1 張')->assertDontSeeText('RA-X-23')->assertDontSeeText('RA-X-21');
    ($this->as)($this->test2)->get($url)->assertNotFound();
    ($this->as)($this->dev2)->get(route('pm.handovers.index', $args))->assertForbidden();
});

it('selects preassigned tests and disabled original owners, rechecks the target and binds previews to the operator', function () {
    ($this->change)('test', null, $this->test)->assertSessionHas('ok');
    $this->test->update(['status' => 'disabled']);
    $args = ['scope' => 'issues', 'role' => 'test', 'owner' => $this->test->id];
    $list = ($this->as)($this->pm)->get(route('pm.handovers.index', $args))->assertOk();
    expect($list->viewData('rows')[$this->i->id]['work'])->toBe('預派測試');
    $body = ['token' => $list->viewData('token'), 'next' => $this->test2->id, 'selected' => json_encode([$this->i->id]), 'reason' => '預派交接'];
    $other = ($this->member)('another-pm', 'internal_pm');
    ($this->as)($other)->post(route('pm.handovers.preview'), $body)->assertSessionHas('err');
    $preview = ($this->as)($this->pm)->post(route('pm.handovers.preview'), $body)->assertOk();
    $confirm = ['token' => $preview->viewData('token')];
    ($this->as)($other)->post(route('pm.handovers.confirm'), $confirm)->assertSessionHas('err');
    $this->test2->update(['status' => 'disabled']);
    ($this->as)($this->pm)->post(route('pm.handovers.confirm'), $confirm)->assertSessionHas('err');
    expect($this->i->refresh()->assignee_test_id)->toBe($this->test->id);
    $this->test2->update(['status' => 'active']);
    ($this->as)($this->pm)->post(route('pm.handovers.confirm'), $confirm)->assertRedirect();
    expect($this->i->refresh()->assignee_test_id)->toBe($this->test2->id);
    ($this->board)($this->test2, 'todo')->assertDontSeeText('assignment-item');
});

it('moves pending closure work for its actual owner, preserving completed and replaced rounds', function () {
    ($this->handoff)();
    $issues = [$this->i->refresh()];
    foreach ([2, 3, 4] as $n) {
        $copy = $this->i->replicate();
        $copy->issue_no = 'RA-C-'.$n;
        $copy->save();
        $issues[] = $copy;
    }
    $close = app(IssueCloseService::class);
    foreach ($issues as $i) {
        $close->request($this->pm, $this->p->id, $i->id, 'closed_pm', '收尾', null);
    }
    $task = fn ($i) => IssueCloseTask::where(['issue_id' => $i->id, 'role' => 'test', 'round' => 1])->sole();
    $close->finishTask($this->test, $this->p->id, $task($issues[3])->id, '先完成', $issues[3]->id);
    $pm = ($this->as)($this->pm);
    $args = ['scope' => 'close', 'role' => 'test', 'owner' => $this->test->id];
    $list = $pm->get(route('pm.handovers.index', $args))->assertOk();
    $rows = $list->viewData('rows');
    expect(count($rows))->toBe(3);
    $body = ['token' => $list->viewData('token'), 'next' => $this->test2->id, 'selected' => json_encode(array_keys($rows)), 'reason' => '收尾交接'];
    $preview = $pm->post(route('pm.handovers.preview'), $body)->assertOk();
    $close->finishTask($this->test, $this->p->id, $task($issues[1])->id, '完成', $issues[1]->id);
    $close->withdraw($this->pm, $this->p->id, $issues[2]->id);
    $close->request($this->pm, $this->p->id, $issues[2]->id, 'closed_pm', '重開', null);
    $url = $pm->post(route('pm.handovers.confirm'), ['token' => $preview->viewData('token')])->assertRedirect()->headers->get('Location');
    $pm->get($url)->assertSeeText('成功 1 張')->assertSeeText('略過 2 張')->assertSeeText('該輪收尾工作已完成。')->assertSeeText('原收尾任務已撤回或輪次已更換。');
    expect($task($this->i)->user_id)->toBe($this->test2->id)->and($this->i->refresh()->assignee_test_id)->toBe($this->test->id)
        ->and($task($issues[1])->done_by)->toBe($this->test->id)
        ->and(IssueCloseTask::where(['issue_id' => $issues[2]->id, 'role' => 'test', 'round' => 2])->sole()->user_id)->toBe($this->test->id);
    expect($pm->get(route('pm.handovers.index', ['owner' => $this->test2->id] + $args))->viewData('rows'))->toHaveCount(1);
});

it('skips completed DEV work without notifying or mutating the historical developer, including on retry', function () {
    $pm = ($this->as)($this->pm);
    $list = $pm->get(route('pm.handovers.index', ['owner' => $this->dev->id]))->assertOk();
    $body = ['token' => $list->viewData('token'), 'next' => $this->dev2->id, 'selected' => json_encode([$this->i->id]), 'reason' => '班表交接'];
    $preview = $pm->post(route('pm.handovers.preview'), $body)->assertOk();
    ($this->handoff)();
    $confirm = ['token' => $preview->viewData('token')];
    $url = $pm->post(route('pm.handovers.confirm'), $confirm)->assertRedirect()->headers->get('Location');
    $pm->get($url)->assertSeeText('成功 0 張')->assertSeeText('略過 1 張')->assertSeeText('已移交下一階段');
    $pm->post(route('pm.handovers.confirm'), $confirm)->assertRedirect($url);
    expect($this->i->refresh()->assignee_dev_id)->toBe($this->dev->id)
        ->and(ActivityEvent::where(['subject_type' => 'issue', 'event_type' => 'assignee_changed'])->count())->toBe(0)
        ->and(DB::table('user_notifications')->where('title', 'like', '%批次改派%')->count())->toBe(0);
    $admin = ($this->member)('audit-no-work', 'project_admin');
    ($this->as)($admin)->get(route('padmin.events'))->assertDontSeeText('班表交接');
});
