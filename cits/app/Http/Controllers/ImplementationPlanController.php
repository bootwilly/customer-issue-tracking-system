<?php

namespace App\Http\Controllers;

use App\Services\Export\ExportBook;
use App\Services\Export\ExportSheet;
use App\Services\Export\XlsxExportService;
use App\Services\Planning\ImplementationPlanService;
use App\Services\Planning\PlanReviewService;
use App\Support\CurrentProject;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class ImplementationPlanController extends Controller
{
    public function __construct(private CurrentProject $current, private PlanReviewService $review, private ImplementationPlanService $plans) {}

    private function data(Request $request, bool $withHistory = false): array
    {
        $filter = $request->validate(['archived' => 'nullable|boolean', 'plan' => 'nullable|integer|min:1', 'tab' => ['nullable', Rule::in(array_keys(PlanReviewService::TABS))],
            'q' => 'nullable|string|max:200', 'status' => 'nullable|string|max:64', 'due' => 'nullable|boolean', 'gate' => 'nullable|boolean', 'owner' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1']);

        return $this->review->dashboard($request->user(), $this->current->id(), $filter, $withHistory);
    }

    public function index(Request $request)
    {
        $data = $this->data($request, $request->query('view') === 'schedule');
        $page = $request->integer('page', 1);
        $rows = $data['rows'];
        $data['rows'] = (new LengthAwarePaginator($rows->forPage($page, 20)->values(), $rows->count(), 20, $page,
            ['path' => route('plans.index')]))->appends($request->except('page'));

        return view('plans.index', $data);
    }

    public function export(Request $request, XlsxExportService $xlsx)
    {
        $data = $this->data($request);
        $label = PlanReviewService::TABS[$data['tab']];
        $sheet = new ExportSheet($label, PlanReviewService::COLUMNS, $data['rows']->all());
        $book = new ExportBook('plan_review', $label.'-'.now('Asia/Taipei')->toDateString().'.xlsx', [$sheet],
            ['計畫' => $data['plans']->get($data['selected'])?->name ?? '全部', '關鍵字' => $data['filter']['q'] ?? '',
                '修復狀態' => $data['statuses']->get($data['filter']['status'] ?? '')?->name ?? '全部',
                '交接主責' => $data['names']->get($data['filter']['owner'] ?? 0) ?? '全部',
                '只看影響里程碑' => empty($data['filter']['gate']) ? '否' : '是',
                '只看到期追蹤' => empty($data['filter']['due']) ? '否' : '是']);

        return $xlsx->download($book, $request->user(), $this->current->id(), $this->current->get()->name);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:180', 'project_id' => 'required|integer', 'request_key' => 'required|uuid']);
        abort_unless((int) $data['project_id'] === $this->current->id(), 409);
        $id = $this->plans->create($request->user(), $this->current->id(), $data['name'], $data['request_key']);

        return redirect()->route('plans.index', ['plan' => $id]);
    }

    public function change(Request $request, int $plan, string $operation)
    {
        $this->plans->access($request->user(), $this->current->id());
        $number = 'required|integer|min:1';
        $date = 'date_format:Y-m-d|after_or_equal:1900-01-01|before:2200-01-01';
        $text = 'required|string|max:3000';
        $gantt = ['task_id' => $number, 'date' => 'required|'.$date, 'selected' => 'sometimes|array',
            'selected.*' => 'integer|min:1|distinct'];
        $operations = [
            'gantt-preview' => $gantt,
            'gantt-save' => $gantt + ['confirm' => 'required|string|size:64', 'retain' => 'sometimes|boolean', 'reason' => 'nullable|string|max:3000'],
            'archive' => [],
            'restore' => ['reason' => $text],
            'phase' => ['name' => 'required|string|max:180'],
            'task' => ['task_id' => 'nullable|integer|min:1', 'phase_id' => $number, 'kind' => ['required', Rule::in(array_keys(config('implementation.kinds')))],
                'title' => 'required|string|max:180', 'owner_id' => $number, 'starts_on' => 'required|'.$date, 'ends_on' => 'required|'.$date.'|after_or_equal:starts_on',
                'criterion' => $text, 'exception_days' => 'nullable|string|max:4000', 'participation_days' => 'nullable|string|max:4000'],
            'report' => ['task_id' => $number, 'forecast_on' => 'nullable|'.$date, 'actual_on' => 'nullable|'.$date.'|before_or_equal:'.now('Asia/Taipei')->toDateString(), 'risk_note' => 'nullable|string|max:3000'],
            'assign' => ['issue_id' => $number, 'task_id' => 'nullable|integer|min:1', 'from_plan' => 'nullable|integer|min:1', 'meeting_item_id' => 'nullable|integer|min:1', 'decision' => ['required', Rule::in(array_keys(config('implementation.decisions')))],
                'scope_added' => 'nullable|boolean', 'reason' => 'nullable|string|max:3000'],
            'impact' => ['task_id' => $number, 'issue_id' => $number, 'kind' => ['required', Rule::in(array_keys(config('implementation.impacts')))]],
            'waive' => ['task_id' => $number, 'issue_id' => $number, 'reason' => $text],
            'dependency' => ['task_id' => $number, 'predecessor_id' => $number],
            'reschedule' => ['preview' => 'required|string|size:64'],
            'threshold' => ['buffer_days' => 'required|integer|min:0|max:365'],
            'baseline' => ['reason' => $text],
            'action' => ['task_id' => $number, 'owner_id' => $number, 'contact' => 'required|string|max:180', 'next_action' => $text, 'follow_on' => 'required|'.$date],
            'action_result' => ['action_id' => $number, 'outcome' => $text],
            'action_owner' => ['action_id' => $number, 'owner_id' => $number],
        ];
        abort_unless(isset($operations[$operation]), 404);
        $data = $request->validate($operations[$operation] + ['revision' => $number]);
        if ($operation === 'gantt-preview') {
            return response()->json($this->plans->previewGantt($request->user(), $this->current->id(), $plan, $data));
        }
        $this->plans->change($request->user(), $this->current->id(), $plan, $operation, $data);

        if ($operation === 'gantt-save') {
            return response()->json(['saved' => true]);
        }

        return redirect()->route('plans.index', ['plan' => $plan, 'archived' => $operation === 'archive' ? 1 : null, 'tab' => in_array($operation, ['action', 'action_result', 'action_owner']) ? 'actions' : 'repairs'])->with('ok', '計畫已更新。');
    }
}
