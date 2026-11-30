@include('plans.form', ['operation'=>'task','submit'=>$item ? '儲存任務' : '新增項目','fields'=>[
    'task_id'=>['','hidden',$item?->id], 'phase_id'=>['階段','select',$phaseOptions,$item?->phase_id],
    'kind'=>['類型','select',config('implementation.kinds'),$item?->kind ?? 'task'],
    'title'=>['工作名稱','text',$item?->title,true],'owner_id'=>['主責','select',$members,$item?->owner_id],
    'starts_on'=>['開始','date',$item?->starts_on,true],'ends_on'=>['結束／里程碑日','date',$item?->ends_on,true],
    'criterion'=>['完成條件','text',$item?->criterion,true],
    'exception_days'=>['例外工作日（YYYY-MM-DD，逗號分隔）','text',implode(',',json_decode($item?->exception_days ?? '[]',true) ?: [])],
    'participation_days'=>['指定投入日（空白使用任務工作日）','text',implode(',',json_decode($item?->participation_days ?? '[]',true) ?: [])]
]])
