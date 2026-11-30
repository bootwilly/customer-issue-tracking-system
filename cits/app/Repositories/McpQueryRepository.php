<?php

namespace App\Repositories;

use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/** Read-only queries for the MCP server. Never writes. */
class McpQueryRepository
{
    /** @return Collection<int, Project> active projects the user may reach (admins: all). */
    public function accessibleProjects(User $user): Collection
    {
        $q = Project::where('status', 'active');
        if (! $user->is_admin) {
            $q->whereIn('id', $user->projects()->select('projects.id'));
        }

        return $q->orderBy('code')->get(['id', 'code', 'name']);
    }

    public function issueInProject(int $projectId, string $number): ?Issue
    {
        return Issue::where('project_id', $projectId)->where('issue_no', $number)
            ->with(['dev:id,name', 'tester:id,name', 'creator:id,name', 'mesPage:id,name', 'package:id,name',
                'dueRequests.requester:id,name', 'comments.author:id,name', 'addenda.author:id,name', 'closeTasks.user:id,name', 'closeTasks.doneBy:id,name'])
            ->first();
    }
}
