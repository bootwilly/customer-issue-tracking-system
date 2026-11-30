<?php

namespace App\Services\Mcp;

use App\Exceptions\BusinessException;
use App\Models\Project;
use App\Models\User;
use App\Repositories\McpQueryRepository;
use App\Services\Dev\DevService;
use App\Services\Test\TestService;
use App\Services\WorkbenchService;
use Closure;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Spatie\Permission\PermissionRegistrar;

class McpQueryService
{
    public function __construct(
        private McpQueryRepository $repo,
        private DevService $dev,
        private TestService $test,
        private WorkbenchService $workbench,
        private McpIssueReader $issues,
        private PermissionRegistrar $permissions,
    ) {}

    public function listProjects(User $user): array
    {
        return $this->repo->accessibleProjects($user)->map(fn ($project) => $this->inProject($user, $project,
            fn () => $project->only('code', 'name') + ['modules' => $this->modules($user, $project->id)]))->all();
    }

    public function query(User $user, string $module, array $args): array
    {
        $project = $this->repo->accessibleProjects($user)->firstWhere('code', '===', trim($args['project']));
        if (! $project) {
            throw new BusinessException('找不到可查詢的專案。');
        }

        return $this->inProject($user, $project, function () use ($user, $module, $args, $project) {
            if (! in_array($module, $this->modules($user, $project->id), true)) {
                throw new BusinessException('沒有權限檢視此模組。');
            }
            $data = match (true) {
                $module === 'workbench' => $this->work($user, $project->id, $args),
                isset($args['issue_no']) => $this->issues->detail($user, $project->id, $args['issue_no'], $module),
                default => $this->issues->board($user, $project->id, $module, $args),
            };

            return ['project' => $project->code, 'project_name' => $project->name, 'module' => $module] + $data;
        });
    }

    private function modules(User $user, int $pid): array
    {
        $modules = ['workbench'];
        if ($this->dev->canView($user, $pid)) {
            $modules[] = 'dev';
        }
        if ($this->test->canView($user, $pid)) {
            $modules[] = 'test';
        }
        if ($user->seesInternal() && $user->can('issue.view') && $user->hasRole('internal_pm')) {
            $modules[] = 'pm';
        }

        return $modules;
    }

    private function inProject(User $user, Project $project, Closure $query): array
    {
        $previous = $this->permissions->getPermissionsTeamId();
        $this->permissions->setPermissionsTeamId($project->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        try {
            return $query();
        } finally {
            $this->permissions->setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    private function work(User $user, int $pid, array $args): array
    {
        $data = $this->workbench->dashboard($user, $pid, $args['tab'] ?? 'todo', $args['page'] ?? 1, internalWorkOnly: true);

        return Arr::only($data, ['tab', 'counts']) + self::page($data['rows'], function ($row) {
            $result = Arr::only((array) $row, ['action', 'label', 'reference', 'title', 'status', 'statusName',
                'url', 'work_date', 'dateLabel', 'dateFlag']);
            if (isset($row->activity_at)) {
                $result['activity_at'] = tw($row->activity_at);
            }

            return $result;
        });
    }

    public static function page(LengthAwarePaginator $page, Closure $row): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'last_page' => $page->lastPage(), 'rows' => $page->getCollection()->map($row)->values()->all()];
    }
}
