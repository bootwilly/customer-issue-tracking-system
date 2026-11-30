<?php

namespace App\Http\Controllers\Pm;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pm\Concerns\GuardsInternal;
use App\Services\Pm\BulkReassignmentService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PmHandoverController extends Controller
{
    use GuardsInternal;

    public function __construct(private BulkReassignmentService $service) {}

    private function dispatcher(Request $request)
    {
        $this->guard($request, 'issue.view');

        return $this->guard($request, 'issue.dispatch');
    }

    public function index(Request $request)
    {
        $actor = $this->dispatcher($request);
        $args = $request->validate(['scope' => 'sometimes|in:issues,close', 'role' => 'sometimes|in:dev,test', 'owner' => 'nullable|integer|min:1']);

        return view('pm.handover-select', $this->service->selection($actor, $this->pid(), $args['scope'] ?? 'issues', $args['role'] ?? 'dev', $request->integer('owner') ?: null));
    }

    public function preview(Request $request)
    {
        $actor = $this->dispatcher($request);
        $args = $request->validate(['token' => 'required|uuid', 'selected' => 'required|json', 'next' => 'required|integer|min:1', 'reason' => 'required|string|max:500']);
        $ids = json_decode($args['selected'], true);
        if (! is_array($ids) || ! array_is_list($ids) || ! $ids || count(array_filter($ids, 'is_int')) !== count($ids)) {
            throw ValidationException::withMessages(['selected' => '請勾選要改派的工作。']);
        }
        try {
            $preview = $this->service->preview($actor, $this->pid(), $args['token'], $ids, (int) $args['next'], trim($args['reason']));
        } catch (BusinessException $e) {
            return back()->with('err', $e->getMessage());
        }

        return view('pm.handover-preview', $preview);
    }

    public function confirm(Request $request)
    {
        $actor = $this->dispatcher($request);
        $token = $request->validate(['token' => 'required|uuid'])['token'];
        try {
            $event = $this->service->confirm($actor, $this->pid(), $token);
        } catch (BusinessException $e) {
            return redirect()->route('pm.handovers.index')->with('err', $e->getMessage());
        }

        return redirect()->route('pm.handovers.show', $event->id);
    }

    public function show(Request $request, int $id)
    {
        $user = $this->guard($request, 'issue.view');
        $data = $this->service->receipt($user, $this->pid(), $id) ?? abort(404);

        return view('pm.handover-result', $data);
    }
}
