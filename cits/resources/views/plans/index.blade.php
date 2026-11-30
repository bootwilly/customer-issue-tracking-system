@extends('layouts.app')
@section('title','實施計畫')
@section('content')
@php
    $scheduleView = request()->query('view') === 'schedule';
    $viewParams = $scheduleView ? ['view'=>'schedule'] : [];
    $scope = $archived ? ['archived'=>1] : [];
    $viewParams += $scope;
    $plan = $plans->get($selected);
    $shownTasks = $selected ? $tasks->where('plan_id',$selected) : $tasks;
    $firstDate = $shownTasks->min('starts_on');
    $lastDate = $shownTasks->max('ends_on');
    $offset = fn($a,$b) => (int) \Carbon\CarbonImmutable::parse($a)->diffInDays(\Carbon\CarbonImmutable::parse($b));
    $span = $firstDate ? 1+$offset($firstDate,$lastDate) : 1;
    $issueOptions = $issues->map(fn($i)=>$i->issue_no.' '.$i->title);
    $taskOptions = $shownTasks->pluck('title','id');
    $phaseOptions = $phases->where('plan_id',$selected)->pluck('name','id');
    $issueField = ['問題','select',$issueOptions];
    $taskField = ['交付項目','select',$taskOptions];
@endphp
<h1 class="mb-3 text-xl font-semibold">實施計畫</h1>
@if($errors->any())<div role="alert" class="text-red-700">{{ implode('；',$errors->all()) }}</div>@endif
<nav aria-label="計畫狀態"><a href="{{ route('plans.index') }}">進行中</a> · <a href="{{ route('plans.index',['archived'=>1]) }}">已封存</a></nav>
@if($archived)<h2>已封存計畫（唯讀）</h2>@endif
<nav class="mb-3 flex flex-wrap gap-3"><a href="{{ route('plans.index',$viewParams) }}">專案總覽</a>
@foreach($plans as $p)<a class="text-indigo-700 underline" href="{{ route('plans.index',['plan'=>$p->id]+$viewParams) }}">{{ $p->name }}</a>@endforeach</nav>
<nav aria-label="計畫檢視" class="my-3 flex gap-4">
<a href="{{ route('plans.index', array_filter(['plan'=>$selected])+$scope) }}" @if(!$scheduleView) aria-current="page" @endif>週會與管理</a>
<a href="{{ route('plans.index', array_filter(['plan'=>$selected,'view'=>'schedule'])+$scope) }}" @if($scheduleView) aria-current="page" @endif>排程檢視</a>
</nav>
@if($plan && $pm && !$scheduleView)
@if($archived)
@include('plans.form',['operation'=>'restore','submit'=>'解除封存','fields'=>['reason'=>['解除封存原因','text','',true]]])
@else
<details><summary>封存計畫</summary><p>封存「{{ $plan->name }}」後將從週會與甘特圖隱藏，全員僅能查閱與匯出。</p>
@include('plans.form',['operation'=>'archive','submit'=>'確認封存','fields'=>[]])</details>
@endif
@endif
@if($plan)
@foreach($archiveHistory->where('plan_id',$selected) as $entry)
<p>封存：{{ $entry->archived_at }} · {{ $names->get($entry->archived_by) }}
@if($entry->restored_at) ／ 解除：{{ $entry->restored_at }} · {{ $names->get($entry->restored_by) }} · {{ $entry->restore_reason }}@endif</p>
@endforeach
@endif
@if($scheduleView)
@include('plans.schedule')
@else
@if($pm && !$archived)
<form method="POST" action="{{ route('plans.store') }}" class="mb-3 flex gap-2">@csrf
<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<input type="hidden" name="project_id" value="{{ session('project_id') }}"><label>計畫名稱 <input required maxlength="180" class="rounded border p-1" name="name"></label><button class="rounded border px-2">建立計畫</button></form>
@endif
@include('plans.weekly')
<h2 class="mt-4 text-lg font-semibold">{{ $plan?->name ?? '全部計畫' }} · 甘特圖</h2>
@if($firstDate)<p class="text-sm">{{ $firstDate }} 至 {{ $lastDate }}</p>@endif
@foreach($phases->when($selected,fn($q)=>$q->where('plan_id',$selected)) as $phase)
@php($items = $shownTasks->where('phase_id',$phase->id))
<h3 class="mt-3 font-semibold">{{ $plans[$phase->plan_id]->name }} / {{ $phase->name }} <small>{{ $items->min('starts_on') }} ～ {{ $items->max('ends_on') }}</small></h3>
@foreach($items as $t)
@php($info = $taskInfo[$t->id])
<details class="border-b bg-white p-2"><summary class="cursor-pointer">
{{ $t->kind==='milestone'?'◆':'▰' }} {{ $t->title }} · {{ $names->get($t->owner_id) }} · {{ $t->starts_on }} ～ {{ $t->ends_on }}
@if($t->actual_on) · 已完成 {{ $t->actual_on }} @endif
@if($info['latest']) · 核定 {{ $info['latest'] }} → 預估 {{ $t->forecast_on ?: $t->ends_on }}（差 {{ $offset($info['latest'],$t->forecast_on ?: $t->ends_on) }} 日）@endif
@if($info['blocks']->isNotEmpty()) <strong class="text-red-700">阻塞 {{ $info['blocks']->count() }}</strong> @endif
<span class="block h-2 bg-slate-100"><span class="block h-2 bg-indigo-600" style="margin-left:{{ 100*$offset($firstDate,$t->starts_on)/$span }}%;width:{{ 100*(1+$offset($t->starts_on,$t->ends_on))/$span }}%"></span></span>
</summary>
<p>完成條件：{{ $t->criterion }} · 預估：{{ $t->forecast_on ?? '待回報' }} · 最新基準：{{ $info['latest'] ?? '—' }} · 已發布 issue：{{ $info['released'] }}/{{ $info['total'] }}</p>
<p>原始基準：{{ $info['first'] ?? '—' }} · 風險：{{ $t->risk_note ?? '—' }}</p>
@foreach($info['refs'] as $ref)<p>{{ $issues[$ref->issue_id]->issue_no }} · {{ $ref->waived_at ? '例外放行' : config('implementation.impacts')[$ref->kind] }} {{ $ref->waiver_reason }} {{ $names->get($ref->waived_by) }}</p>@endforeach
@foreach($waivers->where('task_id',$t->id) as $waiver)<p>例外核准紀錄 · {{ $waiver->issue_no }} · {{ $names->get($waiver->approved_by) }} · {{ $waiver->approved_at }} · {{ $waiver->reason }}</p>@endforeach
@if($plan && $pm && !$archived)@include('plans.task-form',['item'=>$t])@endif
@if($plan && !$archived && (int)$t->owner_id === (int)auth()->id())
@include('plans.form',['operation'=>'report','submit'=>'更新實績','fields'=>['task_id'=>['','hidden',$t->id],'forecast_on'=>['最新預估','date',$t->forecast_on],'actual_on'=>['確認達標日','date',$t->actual_on],'risk_note'=>['風險說明','text',$t->risk_note]]])
@endif
</details>
@endforeach
@endforeach
@if($pm && $plan && !$archived)
<details class="my-4"><summary class="cursor-pointer font-semibold">管理階段、任務與排程</summary>
@include('plans.form',['operation'=>'phase','submit'=>'新增階段','fields'=>['name'=>['階段名稱','text','',true]]])
@if($phaseOptions->isNotEmpty())@include('plans.task-form',['item'=>null])@endif
@include('plans.form',['operation'=>'threshold','submit'=>'更新門檻','fields'=>['buffer_days'=>['緩衝提醒工作天','number',$plan->buffer_days,true]]])
@if($shownTasks->count()>1)
@include('plans.form',['operation'=>'dependency','submit'=>'新增前置關係','fields'=>['predecessor_id'=>['前置項目','select',$taskOptions],'task_id'=>['後續項目','select',$taskOptions]]])
@endif
@foreach($links->whereIn('task_id',$shownTasks->keys()) as $link)<p>{{ $taskOptions[$link->predecessor_id] }} → {{ $taskOptions[$link->task_id] }}</p>@endforeach
@if($moves)<h3>連動預覽</h3>@foreach($moves as $id=>$dates)<p>{{ $taskOptions[$id] }} → {{ $dates['starts_on'] }} ～ {{ $dates['ends_on'] }} @isset($dates['participation_days']) · 建議投入日 {{ implode('、', json_decode($dates['participation_days'],true)) }} @endisset</p>@endforeach
@include('plans.form',['operation'=>'reschedule','submit'=>'確認套用以上日期','fields'=>['preview'=>['','hidden',hash('sha256',json_encode($moves))]]])
@endif
</details>
<details class="my-4"><summary class="cursor-pointer font-semibold">問題分派、交付影響與例外放行</summary>
@include('plans.form',['operation'=>'assign','submit'=>'儲存分診','fields'=>['issue_id'=>$issueField,'meeting_item_id'=>['來源會議項目','optional',$meetings->map(fn($m)=>$m->title.' / '.$m->topic)],'decision'=>['處理決議','select',config('implementation.decisions')],'task_id'=>['主任務','optional',$shownTasks->where('kind','task')->pluck('title','id')],'from_plan'=>['跨計畫轉派：原所屬計畫','optional',$plans->except($selected)->pluck('name','id')],'scope_added'=>['範圍','select',[0=>'原範圍',1=>'追加'],0],'reason'=>['決定理由','text']]])
@include('plans.form',['operation'=>'impact','submit'=>'登記影響','fields'=>['issue_id'=>$issueField,'task_id'=>$taskField,'kind'=>['影響程度','select',config('implementation.impacts')]]])
@include('plans.form',['operation'=>'waive','submit'=>'PM 核准例外','fields'=>['issue_id'=>$issueField,'task_id'=>['受阻里程碑','select',$shownTasks->where('kind','milestone')->pluck('title','id')],'reason'=>['原因、替代措施與期限','text','',true]]])
</details>
@endif
@if($plan)
<details class="my-4"><summary class="cursor-pointer font-semibold">核定基準與改期紀錄</summary>
@foreach($baselines->where('plan_id',$selected) as $b)<details><summary>v{{ $b->version }} · {{ $b->published_at }} · {{ $names->get($b->published_by) }} · {{ $b->reason }}</summary>
@foreach(json_decode($b->snapshot)->tasks as $record)<p>{{ $record->title }} · {{ $record->starts_on }} ～ {{ $record->ends_on }}</p>@endforeach</details>@endforeach
@if($pm && !$archived)@include('plans.form',['operation'=>'baseline','submit'=>'發布核定基準','fields'=>['reason'=>['核定或重訂原因','text','',true]]])@endif
</details>
@endif
@endif
@endsection
