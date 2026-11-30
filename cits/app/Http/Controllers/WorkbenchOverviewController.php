<?php

namespace App\Http\Controllers;

use App\Services\AuthService;
use App\Services\WorkbenchService;
use App\Support\CurrentProject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class WorkbenchOverviewController extends Controller
{
    public function __construct(private AuthService $auth, private WorkbenchService $workbench) {}

    private function filters(Request $request): array
    {
        $rules = [
            'projects' => ['sometimes', 'array', 'list'],
            'projects.*' => ['integer', 'min:1', 'distinct'],
            'tab' => [Rule::in(array_keys(WorkbenchService::TABS))],
            'action' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:150'],
            'date' => ['nullable', Rule::in(['today', 'overdue', 'undated', 'range'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => [Rule::in(['date', 'project'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'page' => ['integer', 'between:1,10000000'],
        ];
        $validator = Validator::make($request->query(), $rules);
        abort_if($validator->fails(), 422, '查詢條件格式錯誤。');
        $filters = array_filter($validator->validated(), fn ($value) => $value !== null);
        if (($filters['date'] ?? '') === 'range' && isset($filters['from'], $filters['to'])) {
            abort_if($filters['from'] > $filters['to'], 422, '結束日期必須晚於或等於起始日期。');
        }

        return $filters;
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $projects = $this->auth->projectsFor($request->user());

        return view('workbench-overview', $this->workbench->overview($request->user(), $projects, $filters));
    }

    public function open(Request $request, CurrentProject $current)
    {
        $filters = $this->filters($request);
        $data = $request->validate([
            'project_id' => ['required', 'integer'],
            'id' => ['required', 'integer'],
            'item_action' => ['required', 'string', 'max:64'],
        ]);
        $user = $request->user();
        $project = $this->auth->projectsFor($user)->where('id', $data['project_id']);
        abort_if($project->isEmpty(), 403);
        $url = $this->workbench->detail($user, $project, $filters['tab'] ?? 'todo', $data['item_action'], $data['id']);
        $current->set((int) $data['project_id']);
        $request->session()->put('overview_return', $filters);

        return redirect()->to($url);
    }
}
