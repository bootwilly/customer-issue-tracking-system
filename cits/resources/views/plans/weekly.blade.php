<h2 class="mt-4 text-lg font-semibold">週會查詢</h2>
<form method="GET" x-data="{ list: @js($tab) }" action="{{ route('plans.index') }}" class="my-2 flex flex-wrap items-end gap-2">
@if($archived)<input type="hidden" name="archived" value="1">@endif
@if($selected)<input type="hidden" name="plan" value="{{ $selected }}">@endif
<label>清單 <select name="tab" x-model="list">@foreach(\App\Services\Planning\PlanReviewService::TABS as $key=>$name)<option value="{{ $key }}" @selected($key===$tab)>{{ $name }}</option>@endforeach</select></label>
<label>關鍵字 <input name="q" class="border" value="{{ $filter['q'] ?? '' }}"></label>
<label x-show="list === 'handover'">交接主責 <select name="owner" :disabled="list !== 'handover'"><option value="">全部</option>@foreach($names->sort() as $personId=>$person)<option value="{{ $personId }}" @selected(($filter['owner'] ?? '')==$personId)>{{ $person }}</option>@endforeach</select></label>
<label x-show="list === 'repairs'">修復狀態 <select name="status" :disabled="list !== 'repairs'"><option value="">全部</option>@foreach($statuses as $st)<option value="{{ $st->code }}" @selected(($filter['status'] ?? '')===$st->code)>{{ $st->name }}</option>@endforeach</select></label>
<label x-show="['repairs','risk','actions'].includes(list)"><input :disabled="!['repairs','risk','actions'].includes(list)" type="checkbox" name="gate" value="1" @checked($filter['gate'] ?? false)>影響里程碑</label>
<label x-show="['risk','actions','handover'].includes(list)"><input :disabled="!['risk','actions','handover'].includes(list)" type="checkbox" name="due" value="1" @checked($filter['due'] ?? false)>到期追蹤</label>
<button class="rounded border px-2">查詢</button><button formaction="{{ route('plans.export') }}" class="rounded border px-2">匯出 Excel</button></form>
<div class="overflow-x-auto"><table class="w-full bg-white text-left text-sm"><thead><tr>
@foreach(\App\Services\Planning\PlanReviewService::COLUMNS as $label)<th class="p-2">{{ $label }}</th>@endforeach
</tr></thead><tbody>@forelse($rows as $row)<tr class="border-t">@foreach(\App\Services\Planning\PlanReviewService::COLUMNS as $key=>$label)<td class="p-2">{{ $row[$key] ?? '—' }}</td>@endforeach</tr>
@empty<tr><td colspan="7" class="p-3">目前沒有符合條件的項目。</td></tr>@endforelse</tbody></table></div>
{{ $rows->links() }}
@if(!$archived && $plan && $tab==='actions')
@if($pm)@include('plans.form',['operation'=>'action','submit'=>'登記協調事項','fields'=>['task_id'=>$taskField,'contact'=>['協調對象','text','',true],'next_action'=>['下一步','text','',true],'owner_id'=>['追蹤人','select',$members],'follow_on'=>['下次追蹤','date','',true]]])@endif
@foreach($actions->whereIn('task_id',$shownTasks->keys())->whereNull('closed_at') as $a)
@if($pm || (int)$a->owner_id===(int)auth()->id())
<details><summary>{{ $a->next_action }} · 回報／交接</summary>
@include('plans.form',['operation'=>'action_result','submit'=>'儲存結果並結案','fields'=>['action_id'=>['','hidden',$a->id],'outcome'=>['協調結果','text','',true]]])
@if($pm)@include('plans.form',['operation'=>'action_owner','submit'=>'轉派追蹤','fields'=>['action_id'=>['','hidden',$a->id],'owner_id'=>['接任者','select',$members,$a->owner_id]]])@endif
</details>@endif
@endforeach
@endif
