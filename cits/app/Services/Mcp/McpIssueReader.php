<?php

namespace App\Services\Mcp;

use App\Exceptions\BusinessException;
use App\Models\Issue;
use App\Models\User;
use App\Repositories\McpQueryRepository;
use App\Services\AttachmentService;
use App\Services\Collab\DependencyService;
use App\Services\Collab\TagService;
use App\Services\Collab\WatchService;
use App\Services\Dev\DevelopmentBriefService;
use App\Services\Dev\DevService;
use App\Services\IssueCloseService;
use App\Services\IssueDispatchService;
use App\Services\IssueService;
use App\Services\Meeting\MeetingService;
use App\Services\Pm\PmQueryService;
use App\Services\SanitizerService;
use App\Services\Test\TestService;
use App\Services\WorkflowService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class McpIssueReader
{
    public function __construct(
        private DevService $dev,
        private DevelopmentBriefService $briefs,
        private TestService $test,
        private PmQueryService $pm,
        private McpQueryRepository $repo,
        private WorkflowService $workflow,
        private IssueDispatchService $dispatch,
        private IssueCloseService $close,
        private IssueService $issues,
        private DependencyService $deps,
        private TagService $tags,
        private SanitizerService $sanitizer,
        private MeetingService $meetings,
        private WatchService $watch,
        private AttachmentService $attachments,
    ) {}

    public function board(User $user, int $pid, string $module, array $args): array
    {
        $page = (int) ($args['page'] ?? 1);
        $tab = $args['tab'] ?? ($module === 'pm' ? 'issues' : 'active');
        $filters = Arr::except($args, ['project', 'page', 'tab']);
        $allowed = match (true) {
            $tab === 'close' => ['status', 'q', 'mine'],
            $tab === 'schedule' => ['mine'],
            $module === 'pm' => ['q', 'status', 'stage', 'origin', 'provenance', 'tags', 'sort'],
            $module === 'test' => ['q', 'status', 'mine'],
            default => ['q', 'status', 'mine', 'overdue'],
        };
        if (array_diff(array_keys($filters), $allowed)) {
            throw new BusinessException('此頁籤不支援指定的篩選條件。');
        }
        $in = ['tab' => $tab] + $filters;
        if (array_key_exists('mine', $in)) {
            $in['f'] = 1;
        }
        if ($module === 'pm') {
            $in['itab'] = $tab;
            if ($tab === 'close') {
                foreach ($filters as $key => $value) {
                    $in['close_'.$key] = $value;
                }
            }
            $data = $this->pm->internalBoard($pid, $user, $in, $page, includeTickets: false);
        } else {
            $service = $module === 'dev' ? $this->dev : $this->test;
            $data = $service->index($user, $pid, $in, $page, includeTickets: false);
        }

        $out = ['tab' => $tab, 'filters' => Arr::only($data['closeFilters'] ?? $data, $allowed) + $filters,
            'status_options' => $data['statusOptions'] ?? []];
        if ($module !== 'pm') {
            $out['pending_close'] = $this->close->pendingFor($user, $pid)->map(fn ($task) => [
                'issue_no' => $task->issue->issue_no, 'title' => $task->issue->title, 'reason' => $task->issue->close_reason,
            ])->all();
        }
        if ($module === 'dev') {
            $out['packages'] = $data['packages']->map(fn ($p) => [
                'name' => $p->name, 'built_at' => tw($p->built_at), 'released_at' => $p->released_at ? tw($p->released_at) : null,
                'released' => (bool) ($p->released_at || $p->has_released_issue),
                'issues' => $data['packageIssues']->get($p->id, collect())->map(fn ($i) => $this->base($i))->values()->all(),
            ])->all();
        }
        if ($tab === 'close') {
            return $out + McpQueryService::page($data['rounds'], fn ($row) => Arr::except($row, ['issue_id']));
        }
        if ($tab === 'schedule') {
            $out['groups'] = collect($data['groups'])->map(fn ($group) => $group->map(fn ($i) => $this->base($i) + [
                'current_due' => $i->current_due?->toDateString(), 'assignee_dev' => $i->dev?->name,
                'dispatched_at' => $data['dispatchTimes'][$i->id] ?? null,
            ])->values()->all())->all();

            return $out;
        }
        if ($module === 'pm') {
            $out['status_options'] = $data['statuses']->pluck('name', 'code')->all();
            $out['options'] = Arr::only($data, ['sourceCounts', 'sourceOptions', 'sortOptions', 'stages', 'origins', 'originLabels', 'tagOptions', 'tagLabels']);
            $out['filters']['sort'] ??= 'created';
        }

        return $out + McpQueryService::page($data['issues'], fn ($issue) => $this->listRow($issue, $module, $data));
    }

    private function listRow(Issue $i, string $module, array $data): array
    {
        $row = $this->base($i) + ['origin' => $i->origin, 'severity' => $i->severity];
        if ($module === 'pm') {
            return $row + $data['timeline'][$i->id] + [
                'source' => $data['sources'][$i->id], 'current_due' => $i->current_due?->toDateString(),
                'assignee_dev' => $i->dev?->name, 'assignee_test' => $i->tester?->name,
                'tags' => $data['issueTags'][$i->id] ?? [], 'blockers' => $data['blockers'][$i->id] ?? [],
            ];
        }

        $row['difficulty'] = $i->difficulty;
        if ($module === 'test') {
            return $row + ($data['testDispatches'][$i->id] ?? IssueDispatchService::NO_TEST_DISPATCH) + [
                'test_scheduled_at' => $i->test_scheduled_at?->toDateString(), 'release_planned_at' => $i->release_planned_at?->toDateString(),
            ];
        }

        return $row + ['current_due' => $i->current_due?->toDateString(), 'rework_count' => $i->rework_count,
            'dispatched_at' => $data['dispatchTimes'][$i->id] ?? null, 'pending_due' => in_array($i->id, $data['dueIds'], true)];
    }

    private function base(Issue $issue): array
    {
        return $issue->only('issue_no', 'title', 'status') + ['status_label' => $this->workflow->label('issue', $issue->status),
            'url' => route('issues.show', $issue->id)];
    }

    public function detail(User $user, int $pid, string $number, string $module): array
    {
        $i = $this->repo->issueInProject($pid, trim($number)) ?? throw new BusinessException('找不到這張內部單。');
        $issueFiles = $this->attachments->ownedBy('issue', [$i->id])->get($i->id, collect());
        $commentFiles = $this->attachments->ownedBy('issue_comment', $i->comments->modelKeys());
        $notes = fn ($note, Collection $files) => ['author' => $note->author?->name, 'created_at' => tw($note->created_at)]
            + $this->content($user, (string) $note->content_html, $files);
        $relations = $this->deps->forIssue($i);
        $deps = [];
        foreach (['upstream' => 'dependsOn', 'downstream' => 'issue'] as $direction => $relation) {
            $deps[$direction] = $relations[$direction]->filter(fn ($edge) => $edge->$relation?->project_id == $pid)
                ->map(fn ($edge) => ['kind' => $edge->kind] + $this->base($edge->$relation))->values()->all();
        }
        $threads = $this->meetings->issueThreads($user, $pid, $i->id);

        $brief = $module === 'dev' ? ['development_brief' => $this->briefs->forReader($user, $i)] : [];

        return $this->base($i) + $brief + $i->only('stage', 'severity', 'difficulty', 'origin', 'dev_note', 'rework_count', 'close_reason', 'cancel_reason') + [
            'content_complete' => true,
            'creator' => $i->creator?->name, 'process_type' => $i->process_type ? $this->workflow->lookupLabel('process_type', $i->process_type) : null,
            'assignee_dev' => $i->dev?->name, 'assignee_test' => $i->tester?->name, 'mes_page' => $i->mesPage?->name,
            'package' => $i->package?->name, 'planned_start' => $i->planned_start?->toDateString(), 'planned_due' => $i->planned_due?->toDateString(),
            'current_due' => $i->current_due?->toDateString(), 'test_scheduled_at' => $i->test_scheduled_at?->toDateString(),
            'release_planned_at' => $i->release_planned_at?->toDateString(), 'tags' => $this->tags->of($i->id),
            'closed_at' => $i->closed_at ? tw($i->closed_at) : null,
            'close_target' => $i->close_target,
            'watching' => $this->watch->watchingIssue($user, $i->id),
            'watchers' => $this->watch->issueWatchers($i)->pluck('name')->all(),
            'due_requests' => $i->dueRequests->map(fn ($r) => ['requested_at' => tw($r->created_at),
                'requester' => $r->requester?->name, 'new_due' => $r->new_due?->toDateString(),
                'reason' => $r->reason, 'status' => $r->status])->all(),
            'meeting_threads' => $threads->map(fn ($thread) => [
                'conclusion' => $thread['conclusion'], 'items' => $thread['items']->map(fn ($item) => [
                    'meeting' => $item->meeting?->title, 'topic' => $item->topic, 'status' => $item->status,
                    'discussion' => $item->discussion, 'conclusion' => $item->conclusion, 'owner' => $item->owner?->name,
                    'due' => $item->due_date?->toDateString(), 'url' => route('meetings.show', $item->meeting_id).'#item-'.$item->id,
                ])->all(),
            ])->all(),
            'dependencies' => $deps, 'blockers' => $relations['blockers'],
            'comments' => $i->comments->map(fn ($note) => $notes($note, $commentFiles->get($note->id, collect())))->all(),
            'addenda' => $i->addenda->map(fn ($note) => $notes($note, $issueFiles))->all(),
            'events' => $this->issues->timeline($i)->map(fn ($event) => [
                'at' => tw($event['at']), 'actor' => $event['actor'], 'label' => $event['label'], 'note' => $event['note'],
            ])->all(),
            'close_tasks' => $i->closeTasks->sortByDesc('round')->values()->map(fn ($task) => $task->only('round', 'role', 'status', 'note') + ['owner' => $task->user?->name,
                'done_by' => $task->doneBy?->name, 'done_at' => $task->done_at ? tw($task->done_at) : null])->all(),
        ] + $this->content($user, (string) $i->content_html, $issueFiles) + $this->dispatch->pmTimeline($pid, collect([$i]))[$i->id];
    }

    private function content(User $user, string $html, Collection $bound): array
    {
        $html = $this->sanitizer->clean($html);
        $html = preg_replace('#<(br|/p|/div|/li|/h\d)\b[^>]*>#i', "\n", $html);
        preg_match_all('~(?:href|src)="[^"]*/attachments/(\d+)"~i', $html, $matches);
        $files = $bound->whereIn('id', $matches[1])->filter(fn ($file) => $this->attachments->canView($user, $file));

        return ['content' => trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'attachments' => $files->map(fn ($file) => ['name' => $file->original_name, 'mime' => $file->mime,
                'url' => route('attachments.show', $file->id)])->values()->all()];
    }
}
