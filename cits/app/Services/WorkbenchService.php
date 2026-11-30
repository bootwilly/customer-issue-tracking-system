<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\WorkbenchRepository;
use App\Services\Collab\SavedQueryService;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

class WorkbenchService
{
    public const TABS = ['todo' => '我的待辦', 'team' => '團隊待處理', 'schedule' => '我的排程', 'watch' => '我的追蹤'];

    public function __construct(private WorkbenchRepository $repo, private WorkflowService $wf, private SavedQueryService $saved) {}

    private function context(User $user, bool $internalWorkOnly, array &$stateCache): array
    {
        // The project middleware has selected the permission team for this request.
        $internal = $user->seesInternal();
        $issue = $internal && $user->can('issue.view');
        $pm = $issue && $user->can('issue.edit_pm');
        $ticket = $user->can('ticket.view');
        $can = [
            'meeting' => $user->can('meeting.view'), 'issue' => $issue,
            'dev' => $issue && $user->can('dev.manage'), 'test' => $issue && $user->can('test.manage'),
            'release' => $issue && $user->can('release.manage'), 'approve' => $issue && $user->can('due.approve') && (! $internalWorkOnly || $user->hasRole('internal_pm')),
            'accept' => $pm && $user->can('ticket.accept'), 'settle' => $pm && $user->can('ticket.settle'),
            'seen' => $issue && $user->can('ticket.needinfo'),
            'answer' => $ticket && $user->isClient() && $user->can('ticket.comment'),
            'confirm' => $ticket && $user->actsAsClient() && $user->can('ticket.close'),
            'watch_ticket' => $ticket && ($issue || $user->actsAsClient()),
        ];
        // Workflow definitions are shared. Resolve them once for projects with the same relevant grants.
        $key = implode(':', [(int) $internalWorkOnly, (int) $issue, (int) $can['accept'], (int) $can['confirm']]);
        if (isset($stateCache[$key])) {
            return ['internal' => $internal, 'can' => $can, 'states' => $stateCache[$key]];
        }
        $states = [];
        if (! $internalWorkOnly) {
            $states = ['open' => $this->wf->ticketScopeCodes(null)];
            $activeTickets = $this->wf->statusMap('ticket')->where('is_terminal', false)->keys();
            foreach (['accept' => 'ticket.accept', 'confirm' => 'ticket.close'] as $action => $permission) {
                $states[$action] = $can[$action] ? $activeTickets->filter(fn ($status) => $this->wf->targetByPermission('ticket', $status, $permission) !== null)->all() : [];
            }
            $states['answer'] = $activeTickets->diff($states['confirm'])->all();
        }
        foreach (['meeting', 'meeting_item'] as $scope) {
            $states[$scope] = $this->wf->statusMap($scope)->where('is_terminal', false)->keys()->all();
        }
        if ($issue) {
            $active = $this->wf->statusMap('issue')->where('is_terminal', false);
            foreach ($this->wf->lookupMap('stage_role') as $role => $stage) {
                $states[$role] = $active->where('stage', $stage)->keys()->all();
            }
            $states['closing'] = $this->wf->lookupValue('issue_close_state', 'wrapup');
        }
        $stateCache[$key] = $states;

        return compact('internal', 'can', 'states');
    }

    private const ACTIONS = [
        'meeting' => ['追蹤會議事項', 'meeting_item', '事項期限'],
        'approve' => ['審核展延', 'issue', null],
        'accept' => ['接收客戶單', 'ticket', null],
        'review' => ['檢視客戶單', 'ticket', null],
        'answer' => ['補充客戶資料', 'ticket', null],
        'confirm' => ['確認結案', 'ticket', null],
        'watch_ticket' => ['客戶單', 'ticket', null],
        'watch_issue' => ['內部單', 'issue', null],
        'close' => ['完成結案收尾', 'issue', null],
        'dev' => ['處理開發', 'issue', '預計完工'],
        'test' => ['執行測試', 'issue', '排程測試'],
        'release' => ['更新正式環境', 'issue', '預計上線'],
    ];

    private function describe(User $user, iterable $rows): void
    {
        $today = now('Asia/Taipei')->toDateString();
        foreach ($rows as $row) {
            [$row->label, $scope, $row->dateLabel] = self::ACTIONS[$row->action];
            $row->url = match ($row->action) {
                'meeting' => route('meetings.show', $row->parent_id).'#item-'.$row->id,
                'approve' => route('pm.index').'#due-review-'.$row->id,
                'accept' => route('pm.tickets.show', $row->id),
                'review' => route('pm.tickets.show', $row->id),
                'answer' => route('tickets.show', $row->id),
                'confirm' => route('tickets.show', $row->id),
                'watch_ticket' => route($user->actsAsClient() ? 'tickets.show' : 'pm.tickets.show', $row->id),
                'watch_issue' => route('issues.show', $row->id),
                'close' => route('issues.show', $row->id).'#close-tasks',
                'dev' => route('issues.show', $row->id),
                'test' => route('issues.show', $row->id),
                'release' => route('issues.show', $row->id),
            };
            $row->statusName = $this->wf->label($scope, $row->status);
            $row->dateFlag = match (true) {
                ! $row->work_date => '',
                $row->work_date < $today => '已逾期',
                $row->work_date === $today => '今天',
                default => '',
            };
        }
    }

    public function dashboard(User $user, int $project, string $tab, int $page, bool $internalWorkOnly = false): array
    {
        $stateCache = [];
        ['internal' => $internal, 'can' => $can, 'states' => $states] = $this->context($user, $internalWorkOnly, $stateCache);
        [$counts, $rows] = $this->repo->page($project, $user->id, $internal, $can, $states, $tab, $page, includeTickets: ! $internalWorkOnly);
        $rows->withPath(route('workbench'))->appends(['tab' => $tab]);
        $this->describe($user, $rows);

        if ($internalWorkOnly) {
            return compact('counts', 'rows', 'tab');
        }

        $shortcuts = [];
        foreach (['pm' => '問題管理', 'dev' => '開發管理', 'test' => '測試管理', 'client' => '客戶單'] as $scope => $module) {
            foreach ($this->saved->list($user, $project, $scope) as $saved) {
                $shortcuts[] = ['module' => $module, 'name' => $saved->name, 'url' => $this->saved->url($saved)];
            }
        }

        return compact('counts', 'rows', 'tab', 'shortcuts') + ['tabs' => self::TABS];
    }

    private function projectContexts(User $user, Collection $projects): array
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $contexts = [];
        $stateCache = [];
        try {
            foreach ($projects as $project) {
                $registrar->setPermissionsTeamId($project->id);
                $user->unsetRelation('roles')->unsetRelation('permissions');
                $contexts[$project->id] = $this->context($user, false, $stateCache);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }

        return $contexts;
    }

    public function overview(User $user, Collection $projects, array $filters): array
    {
        $tab = $filters['tab'] ?? 'todo';
        $selected = isset($filters['projects']) ? $projects->whereIn('id', $filters['projects']) : $projects;
        $contexts = $this->projectContexts($user, $selected);
        [$counts, $rows, $facets] = $this->repo->overview($contexts, $user->id, $filters, $tab);
        $this->describe($user, $rows);
        $rows->withPath(route('overview'))->appends($filters);
        $actions = $statuses = [];
        foreach ($facets as $facet) {
            [$label, $scope] = self::ACTIONS[$facet->action];
            $actions[$facet->action] = $label;
            $statuses[$facet->status] = $this->wf->label($scope, $facet->status);
        }

        return compact('projects', 'filters', 'tab', 'counts', 'rows', 'actions', 'statuses') + ['tabs' => self::TABS];
    }

    public function detail(User $user, Collection $project, string $tab, string $action, int $id): string
    {
        $contexts = $this->projectContexts($user, $project);
        $item = $this->repo->overviewItem($contexts, $user->id, $tab, $action, $id);
        abort_unless($item, 404);
        $this->describe($user, [$item]);

        return $item->url;
    }
}
