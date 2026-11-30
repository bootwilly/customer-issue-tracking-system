<?php

use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Repositories\ProjectRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\PermissionRegistrar;

// Feature suite requires an operator-authorized disposable database (RefreshDatabase).
beforeEach(function () {
    $this->project = Project::create(['code' => 'PL', 'name' => '測試計畫專案', 'ticket_prefix' => 'PL']);
    $this->user = User::create(['account' => 'plan-pm', 'name' => 'PM', 'email' => 'pm@example.test', 'password' => 'test123', 'user_type' => 'internal', 'status' => 'active']);
    $this->project->members()->attach($this->user->id);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->project->id);
    $this->user->assignRole('internal_pm');
    $this->actingAs($this->user)->withSession(['project_id' => $this->project->id]);
    $input = ['project_id' => $this->project->id, 'name' => '一期', 'request_key' => (string) Str::uuid()];
    $this->post(route('plans.store'), $input)->assertRedirect();
    $this->post(route('plans.store'), $input)->assertRedirect();
    expect(DB::table('implementation_plans')->where('project_id', $this->project->id)->count())->toBe(1);
    $this->plan = DB::table('implementation_plans')->where('project_id', $this->project->id)->value('id');
    $this->save = function ($op, $fields) {
        $version = DB::table('implementation_plans')->where('id', $this->plan)->value('revision');

        return $this->post(route('plans.change', [$this->plan, $op]), $fields + ['revision' => $version]);
    };
});

it('T01 T05 persists the plan tree and baselines and rejects stale or cross-project writes', function () {
    ($this->save)('phase', ['name' => '驗證'])->assertSessionHasNoErrors();
    ($this->save)('phase', ['name' => '重複', 'revision' => 1])->assertStatus(409);
    $phase = DB::table('plan_phases')->where('plan_id', $this->plan)->value('id');
    $data = ['phase_id' => $phase, 'kind' => 'milestone', 'title' => '簽認', 'starts_on' => '2026-06-10', 'ends_on' => '2026-06-10', 'criterion' => '客戶簽認', 'owner_id' => $this->user->id];
    ($this->save)('task', $data)->assertSessionHasNoErrors();
    $task = DB::table('plan_tasks')->where('plan_id', $this->plan)->value('id');
    ($this->save)('baseline', ['reason' => '首次核定'])->assertSessionHasNoErrors();
    ($this->save)('report', ['task_id' => $task, 'forecast_on' => '2026-06-12'])->assertSessionHasNoErrors();
    ($this->save)('task', ['task_id' => $task, 'starts_on' => '2026-06-15', 'ends_on' => '2026-06-15'] + $data)->assertSessionHasNoErrors();
    ($this->save)('baseline', ['reason' => '追加範圍'])->assertSessionHasNoErrors();
    $snap = DB::table('plan_baselines')->where('plan_id', $this->plan)->orderBy('version')->pluck('snapshot')->map(fn ($s) => json_decode($s)->tasks[0]->ends_on);
    expect($snap->all())->toBe(['2026-06-10', '2026-06-15']);
    $other = Project::create(['code' => 'ZZ', 'name' => '乙廠', 'ticket_prefix' => 'ZZ']);
    $this->project->members()->detach($this->user->id);
    $other->members()->attach($this->user->id);
    $this->withSession(['project_id' => $other->id])->get(route('plans.index', ['plan' => $this->plan]))->assertNotFound();
    $this->get(route('plans.export', ['plan' => $this->plan]))->assertNotFound();
});

it('T03 T08 keeps open bugs without tasks visible and hides recycled issues through the normal report', function () {
    $issue = Issue::create(['project_id' => $this->project->id, 'created_by' => $this->user->id, 'issue_no' => 'PL-TEST', 'title' => '補印失敗', 'origin' => 'pm', 'stage' => 'DEV', 'status' => 'dev_todo', 'process_type' => 'bug', 'content_html' => '測試']);
    ($this->save)('assign', ['issue_id' => $issue->id, 'decision' => 'current'])->assertSessionHasNoErrors();
    $url = route('plans.index', ['plan' => $this->plan]);
    $this->get($url)->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1);
    $issue->delete();
    $this->get($url)->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 0);
    $issue->restore();
    $this->get($url)->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1);
});

it('archives and restores the whole plan through weekly, Gantt, export and stale form entry points', function () {
    $first = $this->plan;
    $this->post(route('plans.store'), ['project_id' => $this->project->id, 'name' => '二期', 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $second = DB::table('implementation_plans')->where('project_id', $this->project->id)->where('name', '二期')->value('id');
    $issue = Issue::create(['project_id' => $this->project->id, 'created_by' => $this->user->id, 'issue_no' => 'ARCH-1', 'title' => '兩期共用問題', 'origin' => 'pm', 'stage' => 'DEV', 'status' => 'dev_todo', 'process_type' => 'bug', 'content_html' => '測試']);
    foreach ([$first => '一期交付', $second => '二期交付'] as $id => $title) {
        $this->plan = $id;
        ($this->save)('phase', ['name' => '驗收'])->assertSessionHasNoErrors();
        $phase = DB::table('plan_phases')->where('plan_id', $id)->value('id');
        $task = ['phase_id' => $phase, 'kind' => 'task', 'title' => $title, 'starts_on' => '2025-01-06', 'ends_on' => '2025-01-06', 'criterion' => '簽核', 'owner_id' => $this->user->id];
        ($this->save)('task', $task)->assertSessionHasNoErrors();
        $tid = DB::table('plan_tasks')->where('plan_id', $id)->value('id');
        ($this->save)('impact', ['issue_id' => $issue->id, 'task_id' => $tid, 'kind' => 'blocked'])->assertSessionHasNoErrors();
        if ($id === $first) {
            $oldTask = $task + ['task_id' => $tid];
            ($this->save)('assign', ['issue_id' => $issue->id, 'decision' => 'current', 'task_id' => $tid])->assertSessionHasNoErrors();
            ($this->save)('baseline', ['reason' => '核定一期'])->assertSessionHasNoErrors();
        }
    }
    $this->plan = $first;
    $old = DB::table('implementation_plans')->where('id', $first)->value('revision');
    ($this->save)('archive', [])->assertSessionHasNoErrors();
    ($this->save)('task', ['revision' => $old, 'ends_on' => '2025-01-08'] + $oldTask)->assertStatus(409);
    ($this->save)('phase', ['name' => '不應建立'])->assertStatus(409);
    $this->plan = $second;
    ($this->save)('assign', ['issue_id' => $issue->id, 'decision' => 'current', 'from_plan' => $first])->assertSessionHasErrors('plan');
    $this->plan = $first;
    $this->get(route('plans.index'))->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1 && $r[0]['delivery'] === '二期交付（'.config('implementation.impacts.blocked').'）');
    $this->get(route('plans.index', ['tab' => 'risk']))->assertOk()->assertViewHas('rows', fn ($r) => $r->total() === 1 && $r[0]['plan_id'] == $second);
    $this->get(route('plans.index', ['view' => 'schedule']))->assertOk()->assertViewHas('tasks', fn ($t) => $t->pluck('plan_id')->all() === [$second]);
    $gantt = $this->get(route('plans.index', ['view' => 'schedule']))->getContent();
    expect(preg_match('/<script[^>]*data-schedule-data[^>]*>(.*?)<\/script>/s', $gantt, $matches))->toBe(1);
    $chart = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    expect(collect($chart['groups'])->pluck('items')->collapse()->pluck('title')->all())->toBe(['二期交付']);

    $archive = ['archived' => 1, 'plan' => $first, 'tab' => 'risk', 'q' => '一期交付'];
    $member = User::create(['account' => 'archive-member', 'name' => '專案成員', 'email' => 'member@example.test', 'password' => 'test123', 'user_type' => 'internal', 'status' => 'active']);
    $this->project->members()->attach($member->id);
    $other = Project::create(['code' => 'OP', 'name' => '他案', 'ticket_prefix' => 'OP']);
    $other->members()->attach($member->id);
    app(ProjectRepository::class)->syncRoles($member, $other->id, ['internal_pm']);
    $this->actingAs($member);
    ($this->save)('restore', ['reason' => '無權'])->assertForbidden();
    $this->get(route('plans.index', $archive))->assertOk()->assertSeeText('核定一期')->assertDontSeeText('新增階段')->assertDontSeeText('解除封存原因')
        ->assertViewHas('rows', fn ($r) => $r->total() === 1 && $r[0]['title'] === '一期交付' && str_contains($r[0]['detail'], '排程 2025-01-06'));
    $download = $this->get(route('plans.export', $archive))->assertOk();
    $reader = new Reader;
    $reader->open($download->baseResponse->getFile()->getPathname());
    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            expect($rows)->toHaveCount(2)->and($rows[1][1])->toBe('一期交付')->and($rows[1][6])->toContain('排程 2025-01-06');
            break;
        }
    } finally {
        $reader->close();
    }
    $this->withSession(['project_id' => $other->id])->get(route('plans.index', $archive))->assertNotFound();
    $this->get(route('plans.export', $archive))->assertNotFound();
    ($this->save)('restore', ['reason' => '跨案'])->assertNotFound();
    $this->actingAs($this->user)->withSession(['project_id' => $this->project->id]);
    ($this->save)('restore', ['reason' => '   '])->assertSessionHasErrors('reason');
    ($this->save)('restore', ['reason' => '客戶追加驗收'])->assertSessionHasNoErrors();
    $entry = DB::table('plan_archives')->where('plan_id', $first)->sole();
    expect($entry->archived_by)->toBe($this->user->id)->and($entry->restored_by)->toBe($this->user->id)->and($entry->restore_reason)->toBe('客戶追加驗收')
        ->and($entry->archived_at)->not->toBeNull()->and($entry->restored_at)->not->toBeNull();
    foreach (['weekly', 'schedule'] as $view) {
        $this->get(route('plans.index', ['view' => $view]))->assertOk()->assertViewHas('plans', fn ($plans) => $plans->has([$first, $second]));
    }
    ($this->save)('phase', ['name' => '復原後可編輯'])->assertSessionHasNoErrors();
    $this->actingAs($member);
    ($this->save)('phase', ['name' => '越權'])->assertForbidden();
    ($this->save)('archive', [])->assertForbidden();
    $this->actingAs($this->user);
    ($this->save)('archive', [])->assertSessionHasNoErrors();
    expect(DB::table('plan_archives')->where('plan_id', $first)->count())->toBe(2);
    $outsider = User::create(['account' => 'archive-admin', 'name' => '非成員', 'email' => 'outside@example.test', 'password' => 'test123', 'is_admin' => true, 'user_type' => 'internal', 'status' => 'active']);
    $this->actingAs($outsider)->withSession(['project_id' => $this->project->id]);
    $this->get(route('plans.index', $archive))->assertForbidden();
    $this->get(route('plans.export', $archive))->assertForbidden();
});

it('commits a confirmed Gantt batch atomically and projects the same dates into history, baseline, weekly risk and XLSX', function () {
    ($this->save)('phase', ['name' => '交付'])->assertSessionHasNoErrors();
    $phase = DB::table('plan_phases')->where('plan_id', $this->plan)->value('id');
    $ids = [];
    foreach ([['資料轉入', '07', '09'], ['整合測試', '11', '14'], ['上線簽核', '15', '15']] as [$name,$a,$b]) {
        ($this->save)('task', ['phase_id' => $phase, 'kind' => $a === $b ? 'milestone' : 'task', 'title' => $name,
            'owner_id' => $this->user->id, 'criterion' => '簽核', 'starts_on' => '2026-12-'.$a, 'ends_on' => '2026-12-'.$b])->assertSessionHasNoErrors();
        $ids[] = DB::table('plan_tasks')->where('plan_id', $this->plan)->where('title', $name)->value('id');
    }
    [$root,$test,$gate] = $ids;
    foreach ([[$root, $test], [$test, $gate]] as [$parent,$child]) {
        ($this->save)('dependency', ['task_id' => $child, 'predecessor_id' => $parent])->assertSessionHasNoErrors();
    }
    ($this->save)('baseline', ['reason' => '原核定版'])->assertSessionHasNoErrors();
    $revision = DB::table('implementation_plans')->where('id', $this->plan)->value('revision');
    $input = ['revision' => $revision, 'task_id' => $root, 'date' => '2026-12-09', 'selected' => [$test]];
    $previewUrl = route('plans.change', [$this->plan, 'gantt-preview']);
    $saveUrl = route('plans.change', [$this->plan, 'gantt-save']);
    $preview = $this->postJson($previewUrl, $input)->assertOk()->json();
    $rows = collect($preview['rows'])->keyBy('id');
    expect($rows[$test]['start'])->toBe('2026-12-14')->and($rows[$gate]['conflict'])->toBeTrue()
        ->and($rows[$gate]['depth'])->toBe(2)->and($preview['reason_required'])->toBeTrue();
    $body = $input + ['confirm' => $preview['confirm']];
    $this->postJson($saveUrl, $body)->assertUnprocessable();
    $this->postJson($saveUrl, $body + ['retain' => true])->assertUnprocessable();
    $this->postJson($saveUrl, ['confirm' => str_repeat('0', 64)] + $body)->assertUnprocessable();
    expect(DB::table('plan_schedule_changes')->count())->toBe(0)
        ->and(DB::table('plan_tasks')->where('id', $root)->value('starts_on'))->toBe('2026-12-07');
    $this->postJson($saveUrl, $body + ['retain' => true, 'reason' => '客戶日期固定'])->assertOk();
    $this->postJson($saveUrl, $body + ['retain' => true, 'reason' => '重送'])->assertConflict();
    $audit = DB::table('plan_schedule_changes')->where('plan_id', $this->plan)->sole();
    expect($audit->changed_by)->toBe($this->user->id)->and($audit->changed_at)->not->toBeNull()
        ->and($audit->reason)->toBe('客戶日期固定')->and(array_column(json_decode($audit->changes, true), 'id'))->toBe([$root, $test]);
    $query = ['plan' => $this->plan, 'tab' => 'risk', 'q' => '整合測試'];
    $this->get(route('plans.index', $query))->assertOk()->assertViewHas('rows', fn ($r) => $r->getCollection()->contains(fn ($row) => $row['title'] === '整合測試' && str_contains($row['status'], '撞期') && str_contains($row['detail'], '2026-12-15')));
    $file = $this->get(route('plans.export', $query))->assertOk()->baseResponse->getFile()->getPathname();
    $reader = new Reader;
    $reader->open($file);
    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            $records = collect(iterator_to_array($sheet->getRowIterator()))->map(fn ($record) => $record->toArray());
            expect($records->first(fn ($record) => $record[1] === '整合測試')[6])->toContain('排程 2026-12-15', '原始基準 2026-12-14');
            break;
        }
    } finally {
        $reader->close();
    }
    $gateInput = ['revision' => $revision + 1, 'task_id' => $gate, 'date' => '2026-12-17'];
    $gatePreview = $this->postJson($previewUrl, $gateInput)->assertOk()->json();
    expect($gatePreview['conflict'])->toBeFalse()->and($gatePreview['reason_required'])->toBeTrue();
    $this->postJson($saveUrl, $gateInput + ['confirm' => $gatePreview['confirm']])->assertUnprocessable();
    $this->postJson($saveUrl, $gateInput + ['confirm' => $gatePreview['confirm'], 'reason' => '客戶確認'])->assertOk();
    $this->get(route('plans.index', ['plan' => $this->plan, 'view' => 'schedule']))->assertOk()
        ->assertViewHas('taskInfo', fn ($info) => $info[$gate]['latest'] === '2026-12-15')->assertSeeText('客戶確認');
    $member = User::create(['account' => 'gantt-member', 'email' => 'gantt@example.test', 'name' => '讀者', 'password' => 'test123', 'user_type' => 'internal', 'status' => 'active']);
    $this->project->members()->attach($member->id);
    $this->actingAs($member)->get(route('plans.index', ['plan' => $this->plan, 'view' => 'schedule']))->assertOk()->assertSeeText('客戶日期固定')->assertDontSee('data-editor', false);
    $this->postJson($saveUrl, $body)->assertForbidden();
    $this->postJson($previewUrl, $input)->assertForbidden();
    $this->actingAs($this->user);
    ($this->save)('archive', [])->assertSessionHasNoErrors();
    $this->postJson($saveUrl,$body)->assertConflict();
    $this->postJson($previewUrl,$input)->assertNotFound();
});
