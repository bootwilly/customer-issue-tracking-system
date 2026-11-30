<?php

use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->viewer = User::create(['account' => 'overview-dev', 'name' => 'Overview', 'email' => 'overview@example.test',
        'password' => 'test123', 'user_type' => 'internal', 'status' => 'active']);
    $this->projects = collect(['Alpha', 'Beta', 'Gamma'])->map(function ($name) {
        return Project::create(['code' => $name, 'name' => $name, 'ticket_prefix' => $name[0]]);
    });
    foreach ($this->projects->take(2) as $project) {
        $project->members()->attach($this->viewer->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($project->id);
        $this->viewer->unsetRelation('roles')->assignRole('dev');
    }
    $this->item = fn ($project, $n, $date) => Issue::create([
        'project_id' => $project->id, 'created_by' => $this->viewer->id, 'assignee_dev_id' => $this->viewer->id,
        'issue_no' => 'OV-'.$n, 'title' => '登入_'.$n, 'content_html' => 'x', 'status' => 'dev_todo',
        'origin' => 'pm', 'stage' => 'DEV', 'current_due' => $date,
    ]);
    $this->actingAs($this->viewer);
});

it('sorts all authorized work before paging and combines overview filters', function () {
    [$a, $b, $other] = $this->projects;
    $dates = [];
    foreach (range(1, 46) as $n) {
        $date = $n === 1 ? null : now()->startOfYear()->addDays($n)->toDateString();
        $dates[$n] = $date;
        ($this->item)($n % 2 ? $a : $b, $n, $date);
    }
    ($this->item)($other, 100, $dates[2]);
    $pages = collect([1, 2, 3])->flatMap(function ($page) {
        $response = $this->get(route('overview', compact('page')))->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['todo'] === 46 && $counts['schedule'] === 45);
        return $response->viewData('rows')->pluck('reference');
    });
    expect($pages->all())->toBe(array_map(fn ($n) => 'OV-'.$n, [...range(2, 46), 1]));
    $filters = ['projects' => [$b->id], 'action' => 'dev', 'status' => 'dev_todo', 'q' => '_2',
        'date' => 'range', 'from' => $dates[20], 'to' => $dates[24], 'dir' => 'desc'];
    $rows = $this->get(route('overview', $filters))->assertOk()->viewData('rows');
    expect($rows->pluck('reference')->all())->toBe(['OV-24', 'OV-22', 'OV-20']);
    $this->get(route('overview', ['q' => '%']))->assertOk()->assertViewHas('counts', fn ($counts) => $counts['todo'] === 0);
    $this->get(route('overview', ['date' => 'undated']))->assertOk()->assertViewHas('counts', fn ($counts) => $counts['todo'] === 1);
    expect(session('project_id'))->toBeNull();
});

it('uses project roles independently and rechecks the item before switching', function () {
    [$a, $b, $other] = $this->projects;
    $item = ($this->item)($b, 1, null);
    $filters = ['tab' => 'todo', 'q' => '登入', 'page' => '1'];
    $open = fn ($project) => $this->post(route('overview.open', $filters), [
        'project_id' => $project->id, 'id' => $item->id, 'item_action' => 'dev',
    ]);
    $this->withSession(['project_id' => $a->id]);
    $open($other)->assertForbidden();
    $open($a)->assertNotFound();
    expect(session('project_id'))->toBe($a->id);
    $open($b)->assertRedirect(route('issues.show', $item->id));
    expect(session('project_id'))->toBe($b->id);
    expect(session('overview_return'))->toMatchArray($filters);
    app(PermissionRegistrar::class)->setPermissionsTeamId($b->id);
    $this->viewer->unsetRelation('roles')->syncRoles(['test']);
    ($this->item)($a, 2, null);
    $this->get(route('overview'))->assertOk()->assertSeeText('登入_2')->assertDontSeeText('登入_1');
    $open($b)->assertNotFound();
});
