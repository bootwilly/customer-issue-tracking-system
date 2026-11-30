<h2 class="mb-2 text-lg font-semibold">{{ $plan?->name ?? '全部計畫' }} · 排程檢視</h2>
@if($shownTasks->isEmpty())
<p>尚無排程項目。請先在「週會與管理」建立階段與任務。</p>
@else
@php
    $calendar = app(\App\Services\Planning\PlanCalendar::class);
    $testingStages = [app(\App\Services\WorkflowService::class)->lookupValue('stage_role','test'), app(\App\Services\WorkflowService::class)->lookupValue('stage_role','release')];
    $groups = $shownTasks->groupBy('phase_id');
    $chart = [];
    foreach ($phases as $phase) {
        if ($selected && $phase->plan_id != $selected) continue;
        $items = [];
        foreach ($groups->get($phase->id, collect()) as $task) {
            $info = $taskInfo[$task->id];
            $blocks = [];
            foreach ($info['blocks'] as $ref) {
                $issue = $issues[$ref->issue_id];
                $owner = in_array($issue->stage, $testingStages, true) ? $issue->assignee_test_id : $issue->assignee_dev_id;
                $blocks[] = implode(' · ', [$issue->issue_no, $issue->title, $statuses->get($issue->status)?->name ?? $issue->status, $names->get($owner) ?? '未指派']);
            }
            $items[] = ['id'=>$task->id, 'title'=>$task->title, 'owner'=>$names->get($task->owner_id), 'kind'=>$task->kind,
                'start'=>$task->starts_on,'end'=>$task->ends_on,'days'=>$task->kind === 'milestone' ? 0 : count($calendar->dates($task->starts_on,$task->ends_on,json_decode($task->exception_days ?? '[]',true) ?: [])),
                'baselineStart'=>$info['latestStart'],'baselineEnd'=>$info['latest'],'criterion'=>$task->criterion,'actual'=>$task->actual_on,
                'released'=>$info['released'],'total'=>$info['total'],'blocks'=>$blocks];
        }
        $chart[] = ['name'=>$phase->name,'plan'=>$plans[$phase->plan_id]->name,'items'=>$items];
    }
    $edges = $links->whereIn('task_id',$shownTasks->keys())->whereIn('predecessor_id',$shownTasks->keys())->map(fn($link)=>[$link->predecessor_id,$link->task_id])->values();
    $payload = ['groups'=>$chart,'edges'=>$edges,'today'=>$today,'calendar'=>config('implementation.calendar'),'weekdays'=>config('implementation.weekdays')];
@endphp
<section data-plan-schedule class="plan-schedule">
<script type="application/json" data-schedule-data>{!! \Illuminate\Support\Js::encode($payload) !!}</script>
<div class="schedule-tools">
<label>刻度 <select data-scale><option value="day">日</option><option value="week">週</option></select></label>
<button type="button" data-prev aria-label="上一段日期">‹</button><strong data-period></strong><button type="button" data-next aria-label="下一段日期">›</button>
<button type="button" data-today>今天</button>
<label><input type="checkbox" data-baseline checked> 核定基準</label>
<span>實線：目前排程　灰線：最新基準　◆：里程碑</span>
</div>
<div class="schedule-scroll"><div class="schedule-grid" data-grid></div></div>
@if($pm && $selected && !$archived)
<p class="text-sm">拖曳色條或里程碑可預覽改期，也可點任務後選「預覽改期」。</p>
<section hidden data-editor data-revision="{{ $plan->revision }}" data-preview="{{ route('plans.change',[$selected,'gantt-preview']) }}" data-save-url="{{ route('plans.change',[$selected,'gantt-save']) }}">
<fieldset>@csrf
<h3>受影響交付清單 · <span data-title></span></h3>
<label>移至日期 <input type="date" data-date></label>
<span role="status" data-message></span>
<div class="overflow-x-auto"><table><thead><tr>@foreach(['連動','交付項目','主責','關係','原排程','預覽排程','緩衝（工作天）','結果'] as $label)<th>{{ $label }}</th>@endforeach</tr></thead><tbody data-rows></tbody></table></div>
<label data-conflict hidden><input type="checkbox" data-retain> 確認保留撞期</label>
<label>本批改期原因<span data-required></span><input maxlength="3000" data-reason></label>
<button type="button" data-cancel>取消</button> <button type="button" data-save disabled>確認儲存</button>
</fieldset></section>
@endif
<div data-detail class="schedule-detail" aria-live="polite"></div>
</section>
@endif

@if($selected && $scheduleHistory->where('plan_id',$selected)->isNotEmpty())
<section class="schedule-history" aria-label="甘特圖改期紀錄">
<h3>甘特圖改期紀錄</h3>
@foreach($scheduleHistory->where('plan_id',$selected) as $batch)
<details><summary>{{ $batch->changed_at }} · {{ $names->get($batch->changed_by) }} · {{ count(json_decode($batch->changes)) }} 項改期</summary>
<p>本批原因：{{ $batch->reason ?: '未填寫' }}</p>
@foreach(json_decode($batch->changes) as $row)
<p>{{ $row->title }}　{{ $row->old_start }} ～ {{ $row->old_end }} → {{ $row->start }} ～ {{ $row->end }}</p>
@endforeach
</details>
@endforeach
</section>
@endif
