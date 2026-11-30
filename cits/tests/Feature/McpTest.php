<?php

use App\Models\ApiToken;
use App\Models\ClientTicket;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

function mcUser(string $account, string $type, array $roles, array $projects, bool $admin = false): User
{
    $u = User::create(['account' => $account, 'name' => "N-$account", 'email' => "$account@mc.test", 'password' => '123456', 'user_type' => $type, 'status' => 'active', 'is_admin' => $admin]);
    foreach ($projects as $p) {
        $p->members()->attach($u->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($p->id);
        $u->assignRole($roles);
    }
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return $u->fresh();
}

function mcIssue(Project $p, User $by, string $no, string $title, string $status = 'pending', array $extra = []): Issue
{
    return Issue::create($extra + [
        'project_id' => $p->id, 'issue_no' => $no, 'origin' => 'pm', 'title' => $title,
        'content_html' => '<p>第一行</p><p>第二行 &amp; more</p><script>x</script>', 'stage' => 'PM', 'status' => $status, 'created_by' => $by->id,
    ]);
}

function mcTicket(Project $p, User $by, string $no, string $title, string $status = 'submitted'): ClientTicket
{
    return ClientTicket::create([
        'project_id' => $p->id, 'ticket_no' => $no, 'ticket_type' => 'anomaly', 'title' => $title,
        'content_html' => '<p>x</p>', 'status' => $status, 'created_by' => $by->id,
    ]);
}

/** Bearer JSON-RPC call against the HTTP endpoint. */
function mcRpc($t, ?string $token, string $method, array $params = [])
{
    $headers = ['Accept' => 'application/json, text/event-stream'];
    if ($token !== null) {
        $headers['Authorization'] = "Bearer $token";
    }

    return $t->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers);
}

beforeEach(function () {
    // Both wrappers query the same in-memory fixture. MCP still applies its SELECT guard.
    $fixture = DB::connection()->getPdo();
    DB::extend('mcp_read', fn ($config, $name) => new SQLiteConnection(
        $fixture, ':memory:', '', ['name' => $name] + $config
    ));
    $this->pa = Project::create(['code' => 'MCA', 'name' => 'Alpha', 'ticket_prefix' => 'MCA']);
    $this->pb = Project::create(['code' => 'MCB', 'name' => 'Beta', 'ticket_prefix' => 'MCB']);
    $this->pm = mcUser('mcpm', 'internal', ['internal_pm'], [$this->pa]);
    $this->other = mcUser('mcother', 'internal', ['internal_pm'], [$this->pb]);
    $this->client = mcUser('mccli', 'client', ['client_pm'], [$this->pa]);
    $this->admin = mcUser('mcadmin', 'internal', [], [], true);
    $this->svc = app(ApiTokenService::class);
});

it('creates a token shown once and stores only its hash', function () {
    $res = $this->actingAs($this->pm)->post(route('account.tokens.store'), ['name' => 'laptop', 'expiry' => '30']);
    $res->assertRedirect(route('account.tokens'));
    $plain = session('plain_token');
    expect($plain)->toStartWith('cits_')->and(strlen($plain))->toBe(45);

    $row = ApiToken::first();
    expect($row->token_hash)->toBe(hash('sha256', $plain))->and($row->expires_at)->not->toBeNull();
    expect(json_encode(DB::table('api_tokens')->get()))->not->toContain($plain);

    $page = $this->actingAs($this->pm)->withSession(['plain_token' => $plain])->get(route('account.tokens'));
    $page->assertOk()->assertSee($plain)->assertSee(url('/mcp'));
    // Flash is gone on the next load: plain token is not retrievable again.
    $this->actingAs($this->pm)->get(route('account.tokens'))->assertOk()->assertDontSee($plain);
});

it('revokes only own tokens and never deletes', function () {
    $mine = $this->svc->create($this->pm, 'a', 'none')['token'];
    $theirs = $this->svc->create($this->other, 'b', 'none')['token'];

    $this->actingAs($this->pm)->post(route('account.tokens.revoke', $theirs->id))->assertSessionHas('err');
    expect($theirs->fresh()->revoked_at)->toBeNull();

    $this->actingAs($this->pm)->post(route('account.tokens.revoke', $mine->id))->assertSessionHas('ok');
    expect($mine->fresh()->revoked_at)->not->toBeNull()->and(ApiToken::count())->toBe(2);
});

it('forbids client users on the token page', function () {
    $this->actingAs($this->client)->get(route('account.tokens'))->assertForbidden();
    $this->actingAs($this->client)->post(route('account.tokens.store'), ['name' => 'x', 'expiry' => 'none'])->assertForbidden();
    expect(ApiToken::count())->toBe(0);
});

it('rejects the mcp endpoint without a valid token', function () {
    mcRpc($this, null, 'tools/list')->assertStatus(401);
    mcRpc($this, 'cits_'.str_repeat('a', 40), 'tools/list')->assertStatus(401);

    $revoked = $this->svc->create($this->pm, 'r', 'none');
    $this->svc->revoke($this->pm, $revoked['token']->id);
    mcRpc($this, $revoked['plain'], 'tools/list')->assertStatus(401);

    $expired = $this->svc->create($this->pm, 'e', '30');
    $expired['token']->forceFill(['expires_at' => now()->subMinute()])->save();
    mcRpc($this, $expired['plain'], 'tools/list')->assertStatus(401);

    $disabled = $this->svc->create($this->other, 'd', 'none');
    $this->other->forceFill(['status' => 'disabled'])->save();
    mcRpc($this, $disabled['plain'], 'tools/list')->assertStatus(401);
});

it('publishes exactly eight read-only tools and leaves token use and session state untouched', function () {
    $tok = $this->svc->create($this->pm, 'ok', 'none');
    $res = mcRpc($this, $tok['plain'], 'tools/list')->assertOk();
    $tools = collect($res->json('result.tools'));
    expect($tools->pluck('name')->sort()->values()->all())->toBe([
        'dev_get_work', 'dev_list_work', 'get_my_workbench', 'list_projects', 'pm_get_issue', 'pm_list_issues', 'test_get_work', 'test_list_work',
    ])->and($tools->where('annotations.readOnlyHint', true))->toHaveCount(8)
        ->and($tok['token']->fresh()->last_used_at)->toBeNull();
    foreach (['list_issues', 'get_issue', 'list_tickets'] as $old) {
        expect(mcRpc($this, $tok['plain'], 'tools/call', ['name' => $old])->json('error'))->not->toBeNull();
    }
});

it('scopes PM to the explicit project role and workbench to the token owner', function () {
    $u = mcUser('dual', 'internal', ['dev'], [$this->pa, $this->pb]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->pa->id);
    $u->assignRole('internal_pm');
    $token = $this->svc->create($u, 'reader', '30')['plain'];
    $query = fn ($name, $args) => mcRpc($this, $token, 'tools/call', ['name' => $name, 'arguments' => $args])->json('result');
    $projects = json_decode($query('list_projects', [])['content'][0]['text'], true);
    expect($projects[0]['modules'])->toContain('pm')->and($projects[1]['modules'])->not->toContain('pm');
    mcIssue($this->pa, $u, 'MCA-I1', '甲案');
    mcIssue($this->pb, $u, 'MCB-I1', '乙案');
    expect($query('pm_get_issue', ['project' => 'MCA', 'issue_no' => 'MCA-I1'])['content'][0]['text'])->toContain('MCA-I1');
    foreach ([
        ['pm_list_issues', ['project' => 'MCB']], ['pm_get_issue', ['project' => 'MCB', 'issue_no' => 'MCB-I1']],
        ['dev_get_work', ['project' => 'MCA', 'issue_no' => 'MCB-I1']], ['dev_list_work', []],
        ['get_my_workbench', ['project' => 'MCA', 'user_id' => $this->other->id]],
    ] as [$tool, $args]) {
        expect($query($tool, $args)['isError'])->toBeTrue();
    }
    $adminToken = $this->svc->create($this->admin, 'admin', '30')['plain'];
    expect(mcRpc($this, $adminToken, 'tools/call', ['name' => 'pm_list_issues', 'arguments' => ['project' => 'MCA']])->json('result.isError'))->toBeTrue();
    $this->pb->members()->detach($u->id);
    expect($query('get_my_workbench', ['project' => 'MCB'])['isError'])->toBeTrue();
});

it('pages watched internal issues after excluding tickets and keeps complete issue text', function () {
    $u = mcUser('dev-reader', 'internal', ['dev'], [$this->pa]);
    $token = $this->svc->create($u, 'work', '30')['plain'];
    $ticket = mcTicket($this->pa, $this->client, 'HIDDEN-T', 'HIDDEN-TITLE');
    DB::table('ticket_watchers')->insert(['user_id' => $u->id, 'ticket_id' => $ticket->id, 'created_at' => now()]);
    foreach (range(1, 21) as $n) {
        $issue = mcIssue($this->pa, $u, 'A-'.$n, '追蹤', 'dev_todo', [
            'stage' => 'DEV', 'content_html' => '<p>'.str_repeat('字', 5100).'結尾</p>', 'assignee_dev_id' => $u->id,
        ]);
        DB::table('issue_watchers')->insert(['user_id' => $u->id, 'issue_id' => $issue->id, 'created_at' => now()]);
    }
    DB::table('ticket_issue_links')->insert(['ticket_id' => $ticket->id, 'issue_id' => $issue->id,
        'based_on_rev' => 1, 'linked_by' => $u->id, 'linked_at' => now()]);
    $call = function ($name, $args) use ($token) {
        $json = mcRpc($this, $token, 'tools/call', ['name' => $name, 'arguments' => ['project' => 'MCA'] + $args])->json('result.content.0.text');
        expect($json)->not->toContain('HIDDEN-T');

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    };
    $watch = $call('get_my_workbench', ['tab' => 'watch', 'page' => 2]);
    expect($watch['counts']['watch'])->toBe(21)->and($watch['total'])->toBe(21)->and($watch['rows'])->toHaveCount(1);
    $list = $call('dev_list_work', ['tab' => 'all', 'mine' => true, 'page' => 2]);
    expect($list['total'])->toBe(21)->and($list['rows'])->toHaveCount(1);
    expect($call('dev_get_work', ['issue_no' => 'A-21'])['content'])->toEndWith('結尾');
});

it('excludes PM ticket queues before counting the workbench', function () {
    mcTicket($this->pa, $this->client, 'T-HIDDEN', '待接收客戶單');
    $token = $this->svc->create($this->pm, 'pm workbench', '30')['plain'];
    $call = mcRpc($this, $token, 'tools/call', ['name' => 'get_my_workbench', 'arguments' => ['project' => 'MCA', 'tab' => 'team']]);
    $rows = json_decode($call->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect($rows['counts']['team'])->toBe(0)->and($rows['rows'])->toBe([]);
});

describe('development brief', function () {
    beforeEach(function () {
        $this->dev = mcUser('brief-dev', 'internal', ['dev'], [$this->pa]);
        $this->next = mcUser('brief-next', 'internal', ['dev'], [$this->pa]);
        $this->issue = mcIssue($this->pa, $this->pm, 'BR-I1', '登錄來源', 'dev_doing', ['stage' => 'DEV', 'assignee_dev_id' => $this->dev->id]);
        $this->token = $this->svc->create($this->dev, 'verification', '30')['plain'];
        $this->page = fn ($u) => $this->actingAs($u)->withSession(['project_id' => $this->pa->id])
            ->get(route('issues.show', $this->issue->id));
        $this->write = fn ($values, $u = null) => $this->actingAs($u ?? $this->dev)->withSession(['project_id' => $this->pa->id])
            ->put(route('dev.brief.save', $this->issue->id), $values + ['revision' => 0, 'intent' => 'save']);
        $this->rpc = fn ($project, $number = 'BR-I1', $name = 'dev_get_work') => mcRpc($this, $this->token, 'tools/call',
            ['name' => $name, 'arguments' => ['project' => $project, 'issue_no' => $number]])->assertOk()->json('result');
        $this->read = fn () => json_decode(($this->rpc)('MCA')['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        $this->complete = ['task_type' => 'feature', 'goal' => '查詢製令', 'deliverable' => 'PO 篩選與驗收',
            'target' => ['system' => 'MES', 'entry' => '建單查詢', 'repo' => 'MES-Web'], 'current_behavior' => '只能以單號查詢',
            'expected_behavior' => '僅顯示可見且相符的製令', 'scope_and_rules' => '完整編號比對',
            'acceptance_cases' => [['id' => 'A1', 'given' => '兩張不同 PO', 'when' => '查 PO-A', 'then' => '只出現 PO-A']],
            'references' => ['issue'], 'reference_notes' => '去識別化測試資料集'];
        $this->question = ['id' => 'Q1', 'question' => '採用精確比對？', 'asked_to' => '生管', 'blocking' => true, 'status' => 'open'];
    });

    it('REG-01 reads the unchanged issue and starts a partial draft in the web form', function () {
        $old = ($this->read)();
        expect($old)->toHaveKey('development_brief')->and($old['development_brief'])->toBeNull()
            ->and($old['content'])->toContain('第一行')->and($old['content_complete'])->toBeTrue();
        ($this->page)($this->dev)->assertOk()->assertSeeText('尚未登錄')->assertSee(route('dev.brief.save', $this->issue->id));
        ($this->write)(['goal' => '調查查詢入口'])->assertSessionHasNoErrors()->assertSessionHas('ok');
        $draft = ($this->read)()['development_brief'];
        expect($draft['state'])->toBe('draft')->and($draft['revision'])->toBe(1)
            ->and($draft['deliverable'])->toBeNull()->and($draft['questions'])->toBe([])->and($draft['confirmed_at'])->toBeNull();
    });

    it('REG-02 keeps unanswered blockers visible and refuses to confirm them', function () {
        $data = $this->complete + ['questions' => [$this->question]];
        ($this->write)($data)->assertSessionHasNoErrors();
        ($this->write)($data + ['revision' => 1, 'intent' => 'confirm'])->assertSessionHasErrors('questions.0.status');
        $brief = ($this->read)()['development_brief'];
        expect($brief['state'])->toBe('clarification_needed')->and($brief['revision'])->toBe(1)
            ->and($brief['questions'][0]['blocking'])->toBeTrue()->and($brief['questions'][0]['asked_to'])->toBe('生管');
    });

    it('REG-03 lets the assigned developer confirm with answers or without questions', function () {
        ($this->write)($this->complete)->assertSessionHasNoErrors();
        ($this->write)($this->complete + ['intent' => 'confirm', 'revision' => 1])->assertSessionHasNoErrors();
        expect(($this->read)()['development_brief']['state'])->toBe('ready');
        $q = ['status' => 'answered'] + $this->question;
        ($this->write)($this->complete + ['questions' => [$q], 'revision' => 2])->assertSessionHasErrors('questions.0.answer');
        $q += ['answer' => '完整編號', 'source' => '生管會議結論'];
        $data = $this->complete + ['questions' => [$q]];
        ($this->write)($data + ['revision' => 2])->assertSessionHasNoErrors();
        ($this->write)($data + ['revision' => 3, 'intent' => 'confirm'])->assertSessionHasNoErrors();
        $issue = ($this->read)();
        $brief = $issue['development_brief'];
        expect($issue['content'])->toContain('第一行')->and($brief['state'])->toBe('ready')
            ->and($brief['questions'][0]['source'])->toBe('生管會議結論')->and($brief['confirmed_by'])->toBe($this->dev->name)
            ->and($brief['confirmed_at'])->not->toBeNull()->and($brief['acceptance_cases'])->toBe($data['acceptance_cases']);
    });

    it('REG-04 rejects incomplete handoff even for an issue in active development', function () {
        ($this->write)(['goal' => '123123', 'intent' => 'confirm'])->assertSessionHasErrors(['goal', 'deliverable', 'acceptance_cases']);
        $data = ['acceptance_cases' => [['id' => 'A1', 'given' => '現場', 'when' => '確認']]] + $this->complete;
        ($this->write)($data + ['intent' => 'confirm'])->assertSessionHasErrors('acceptance_cases.0.then');
        $issue = ($this->read)();
        expect($issue['status'])->toBe('dev_doing')->and($issue['development_brief'])->toBeNull();
    });

    it('REG-05 invalidates changed and reassigned versions and rejects stale edits', function () {
        ($this->write)($this->complete + ['intent' => 'confirm'])->assertSessionHasNoErrors();
        $data = ['goal' => '修訂的目標'] + $this->complete;
        ($this->write)($data + ['revision' => 1])->assertSessionHasNoErrors();
        ($this->write)($data + ['revision' => 1])->assertStatus(409);
        expect(($this->read)()['development_brief']['confirmed_at'])->toBeNull();
        ($this->write)($data + ['revision' => 2, 'intent' => 'confirm'])->assertSessionHasNoErrors();
        $this->actingAs($this->pm)->withSession(['project_id' => $this->pa->id])->post(route('issues.reassign', $this->issue->id), [
            'role' => 'dev', 'previous_id' => $this->dev->id, 'user_id' => $this->next->id, 'reason' => '交班',
        ])->assertSessionHas('ok');
        $brief = ($this->read)()['development_brief'];
        expect($brief['state'])->toBe('draft')->and($brief['revision'])->toBe(4)->and($brief['goal'])->toBe('修訂的目標')
            ->and($brief['confirmed_by'])->toBeNull();
        ($this->write)($data + ['revision' => 4])->assertForbidden();
        ($this->write)($data + ['revision' => 4, 'intent' => 'confirm'], $this->next)->assertSessionHasNoErrors();
        expect(($this->read)()['development_brief']['confirmed_by'])->toBe($this->next->name);
    });

    it('REG-06 returns the web projection and rejects inaccessible sources and projects without MCP writes', function () {
        ($this->write)(['references' => ['meeting:999999']] + $this->complete)->assertSessionHasErrors('references');
        ($this->write)(['reference_notes' => 'https://example.test/tickets/99'] + $this->complete)->assertSessionHasErrors('reference_notes');
        ($this->write)($this->complete + ['intent' => 'confirm'])->assertSessionHasNoErrors();
        ($this->write)($this->complete, $this->next)->assertForbidden();
        $web = ($this->page)($this->dev)->assertOk()->viewData('developmentBrief');
        expect($web['references'])->toContain(['label' => '去識別化測試資料集', 'url' => null]);
        ($this->page)($this->next)->assertOk()->assertSeeText('PO 篩選與驗收')->assertDontSee(route('dev.brief.save', $this->issue->id));
        $other = mcIssue($this->pb, $this->other, 'OTHER-I1', '另一案');
        $snapshot = $this->issue->fresh()->getRawOriginal();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = [$query->connectionName, strtolower(ltrim($query->sql))];
        });
        $first = ($this->read)();
        $second = ($this->read)();
        $cross = ($this->rpc)('MCB', $other->issue_no);
        $wrongNumber = ($this->rpc)('MCA', $other->issue_no);
        expect($first['development_brief'])->toBe($web)->and($second)->toBe($first)
            ->and($cross['isError'])->toBeTrue()->and($wrongNumber['isError'])->toBeTrue()->and($queries)->not->toBeEmpty();
        foreach ($queries as [$connection, $sql]) {
            expect($connection)->toBe('mcp_read')->and($sql)->toStartWith('select');
        }
        expect($this->issue->fresh()->getRawOriginal())->toBe($snapshot);
    });
});
