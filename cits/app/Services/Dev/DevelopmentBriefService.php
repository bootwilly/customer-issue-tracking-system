<?php

namespace App\Services\Dev;

use App\Models\Issue;
use App\Models\User;
use App\Repositories\IssueRepository;
use App\Repositories\UnitOfWork;
use App\Services\AttachmentService;
use App\Services\Meeting\MeetingService;
use App\Support\DevelopmentBrief;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class DevelopmentBriefService
{
    public function __construct(private DevService $dev, private IssueRepository $issues,
        private UnitOfWork $work, private MeetingService $meetings, private AttachmentService $files) {}

    public function canEdit(User $user, Issue $issue): bool
    {
        return $issue->assignee_dev_id === $user->id && $this->dev->canView($user, $issue->project_id)
            && $this->dev->canManage($user, $issue->project_id);
    }

    /** Build allowed links from this issue's sources for the current reader. Never accept a posted URL. */
    public function sources(User $user, Issue $issue): array
    {
        $sources = ['issue' => ['label' => '本單正文與補充', 'url' => route('issues.show', $issue->id)]];
        foreach ($this->meetings->issueThreads($user, $issue->project_id, $issue->id) as $thread) {
            foreach ($thread['items'] as $item) {
                $sources['meeting:'.$item->id] = ['label' => $item->meeting->title.'／'.$item->topic,
                    'url' => route('meetings.show', $item->meeting_id).'#item-'.$item->id];
            }
        }
        foreach ($this->files->ownedBy('issue', [$issue->id])->get($issue->id, collect()) as $file) {
            if ($this->files->canView($user, $file)) {
                $sources['attachment:'.$file->id] = ['label' => $file->original_name, 'url' => route('attachments.show', $file->id)];
            }
        }

        return $sources;
    }

    public function forReader(User $user, Issue $issue, ?array $sources = null): ?array
    {
        $brief = $issue->development_brief;
        if ($brief === null) {
            return null;
        }
        if ($brief['references']) {
            $sources ??= $this->sources($user, $issue);
            $brief['references'] = array_values(Arr::only($sources, $brief['references']));
        }
        foreach (preg_split('/\R/u', $brief['reference_notes'] ?? '', flags: PREG_SPLIT_NO_EMPTY) as $label) {
            if (filled($label)) {
                $brief['references'][] = ['label' => trim($label), 'url' => null];
            }
        }
        unset($brief['reference_notes']);

        return $brief;
    }

    public function save(User $user, int $project, int $id, array $input): void
    {
        $this->work->run(function () use ($user, $project, $id, $input) {
            $issue = $this->issues->findForUpdate($id);
            abort_unless($issue && $issue->project_id === $project, 404);
            abort_unless($this->canEdit($user, $issue), 403);

            $previous = $issue->development_brief;
            abort_if((int) $input['revision'] !== ($previous['revision'] ?? 0), 409, '資料已更新，請重新載入後比對。');
            $payload = DevelopmentBrief::normalize($input);
            if ($payload['references'] && array_diff($payload['references'], array_keys($this->sources($user, $issue)))) {
                throw ValidationException::withMessages(['references' => '參考來源已異動或無法檢視，請重新選擇。']);
            }
            $next = DevelopmentBrief::next($payload, $previous, $input['intent'] === 'confirm', $user);
            if ($next !== $previous) {
                $this->issues->save($issue, ['development_brief' => $next]);
            }
        });
    }
}
