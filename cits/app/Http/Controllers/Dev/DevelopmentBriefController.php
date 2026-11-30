<?php

namespace App\Http\Controllers\Dev;

use App\Http\Controllers\Controller;
use App\Http\Requests\DevelopmentBriefRequest;
use App\Services\Dev\DevelopmentBriefService;
use App\Support\CurrentProject;
use Illuminate\Http\RedirectResponse;

class DevelopmentBriefController extends Controller
{
    public function __invoke(DevelopmentBriefRequest $request, int $id, CurrentProject $project, DevelopmentBriefService $briefs): RedirectResponse
    {
        $briefs->save($request->user(), (int) $project->id(), $id, $request->validated());

        return redirect()->to(route('issues.show', $id).'#development-brief')->with('ok', '開發資料已儲存。');
    }
}
