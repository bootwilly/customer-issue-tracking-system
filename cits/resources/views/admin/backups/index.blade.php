@extends('layouts.app')
@section('title', '備份中心')
@section('content')
@include('admin._tabs', ['active' => 'backups'])
<div class="mx-auto max-w-5xl space-y-6">
    <h1 class="text-2xl font-semibold">備份中心</h1>
    <section class="rounded border bg-white p-5">
        <h2 class="font-semibold">站外 RPO 最近檢查結果</h2>
        @forelse($monitorReport as $source => $result)
        <p>{{ $source === 'site' ? '整站' : substr($source, 12) }} · 上次結果 {{ ['ok'=>'達標','warning'=>'16 小時預警','breach'=>'未達標','unavailable'=>'取件失敗'][$result['level']] }} · 資料時間 {{ $result['data_at'] ?? '無可用還原點' }} · 檢查於 {{ $result['checked_at'] }}</p>
        @empty <p>尚無站外檢查報告。</p> @endforelse
    </section>
    @if(session('status')) <p role="status" class="rounded bg-green-50 p-3">{{ session('status') }}</p> @endif
    @if($errors->any()) <ul role="alert" class="rounded bg-red-50 p-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul> @endif
    <section class="rounded border bg-white p-5">
        <h2 class="mb-3 text-lg font-semibold">遠端目的地</h2>
        <form method="post" action="{{ route('admin.backups.destination') }}" class="grid gap-3 md:grid-cols-3">
            @csrf
            <label>目的地名稱<input class="block w-full rounded border p-2" name="name" maxlength="80" required></label>
            <label>容量上限（bytes，留白不限）<input class="block w-full rounded border p-2" type="number" name="limit_bytes" min="1"></label>
            <label>協定<select class="block w-full rounded border p-2" name="type">@foreach($protocols as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
            <label>主機或 HTTPS 網址<input class="block w-full rounded border p-2" name="endpoint" required></label>
            <label>帳號或 Access Key ID<input class="block w-full rounded border p-2" name="username" autocomplete="off" required></label>
            <label>密碼或 Secret Key<input class="block w-full rounded border p-2" type="password" name="password" autocomplete="new-password" required></label>
            <label>遠端目錄（含 bucket／分享名稱）<input class="block w-full rounded border p-2" name="folder" placeholder="backups/cits" required></label>
            <label>SFTP／SMB 連接埠<input class="block w-full rounded border p-2" type="number" min="1" max="65535" name="port" placeholder="使用協定預設"></label>
            <label>S3 區域<input class="block w-full rounded border p-2" name="region" placeholder="us-east-1"></label>
            <button class="self-end rounded bg-slate-700 px-3 py-2 text-white">新增目的地</button>
        </form>
        @if($profiles)
        <details class="mt-3"><summary>使用維運預設連線</summary>
        <form method="post" action="{{ route('admin.backups.destination') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <label>名稱<input class="block rounded border p-2" name="name" maxlength="80" required></label>
            <label>容量上限（bytes）<input class="block rounded border p-2" type="number" name="limit_bytes" min="1"></label>
            <label>連線設定<select class="block rounded border p-2" name="profile" required>
                @foreach($profiles as $name => $type)<option value="{{ $name }}">{{ $name }}（{{ $type }}）</option>@endforeach
            </select></label>
            <label>遠端目錄<input class="block rounded border p-2" name="folder" placeholder="backups/cits" required></label>
            <button class="rounded bg-slate-700 px-3 py-2 text-white">新增目的地</button>
        </form>
        </details>
        @endif
        @foreach($destinations as $item)
        <p class="mt-3 border-t pt-2">{{ $item['name'] }} · {{ $item['protocol'] }} · {{ $item['endpoint'] }}/{{ $item['folder'] }}</p>
        <p class="text-sm">現行 Base：{{ $item['active_base'] ?? '尚無可用 Base' }}</p>
        @if($item['latest_data'])
        <p>最近可還原資料時間（台北）{{ $item['latest_data']->copy()->tz('Asia/Taipei')->format('Y-m-d H:i:s') }} · 距今 {{ floor($item['latest_data']->diffInHours(now())) }} 小時 · 最近一次驗證 {{ $item['last_verified'] }}</p>
        @endif
        <details><summary>{{ ($item['enabled'] ?? true) ? '連線設定與測試' : '已停用 · 設定' }}</summary>
            <form method="post" action="{{ route('admin.backups.update', $item['id']) }}" class="my-2 flex flex-wrap items-end gap-2">@csrf @method('PUT')
                <label>名稱<input class="block rounded border p-1" name="name" value="{{ $item['name'] }}" required></label>
                <label>遠端目錄<input class="block rounded border p-1" name="folder" value="{{ $item['folder'] }}" required></label>
                <label>容量上限（bytes，留白不限）<input class="block rounded border p-1" type="number" name="limit_bytes" min="1" value="{{ $item['limit_bytes'] ?? '' }}"></label>
                <input type="hidden" name="check_lock" value="0"><label><input type="checkbox" name="check_lock" value="1" @checked($item['check_lock'] ?? false)> 清理前查驗遠端不可變鎖（S3 必查）</label>
                <label>狀態<select name="enabled" class="rounded border p-1"><option value="1" @selected($item['enabled'] ?? true)>啟用</option><option value="0" @selected(!($item['enabled'] ?? true))>停用</option></select></label>
                <button class="rounded border px-2 py-1">儲存變更</button>
            </form>
            <form method="post" action="{{ route('admin.backups.probe', $item['id']) }}">@csrf
                <button class="text-indigo-700 underline">測試寫入與讀回</button>
            </form>
            @isset($item['credential_id'])
            <form method="post" action="{{ route('admin.backups.credentials', $item['id']) }}" class="mt-3 flex flex-wrap items-end gap-2">@csrf @method('PUT')
                <label>新帳號或 Access Key ID<input class="block rounded border p-1" name="username" required></label>
                <label>新密碼或 Secret Key<input class="block rounded border p-1" type="password" autocomplete="new-password" name="password" required></label>
                <button class="rounded border px-2 py-1">更新憑證</button>
            </form>
            @endisset
        </details>
        @if(isset($capacityStates[$item['id']]) && !empty($item['limit_bytes']))
        @php($state = $capacityStates[$item['id']])
        <p>最近容量量測：{{ number_format($state['used'] ?? 0) }} / {{ number_format($item['limit_bytes']) }} bytes · {{ ($state['error'] ?? false) ? '量測失敗' : ([0=>'正常',80=>'80% 預警',90=>'90% 嚴重告警'][$state['level']] ?? '待量測') }} · 待寄通知 {{ count($state['pending']) }}</p>
        @endif
        @endforeach
    </section>
    <section class="rounded border bg-white p-5">
        <h2 class="mb-3 text-lg font-semibold">手動備份</h2>
        @if($destinations)
        <form method="post" action="{{ route('admin.backups.start') }}" class="space-y-3">
            @csrf
            <input type="hidden" name="request_id" value="{{ $requestId }}">
            <label>操作 <select name="mode" class="rounded border p-2">
                <option value="full">手動完整備份（維持現行 Base）</option>
                <option value="base">建立完整備份並啟用新 Base</option>
                <option value="differential">差異備份（無可用 Base 時自動補建）</option>
            </select></label>
            <fieldset class="space-y-1"><legend>備份目的地</legend>
                @foreach($destinations as $item) @if($item['enabled'] ?? true)<label class="block"><input type="checkbox" name="destinations[]" value="{{ $item['id'] }}"> {{ $item['name'] }}</label>@endif @endforeach
            </fieldset>
            <label class="block">保留至 <input class="rounded border p-1" type="date" name="expires" required
                min="{{ now('Asia/Taipei')->addDays(30)->toDateString() }}" value="{{ now('Asia/Taipei')->addDays(30)->toDateString() }}"></label>
            <button class="rounded bg-indigo-700 px-4 py-2 text-white">建立備份</button>
        </form>
        @else <p>新增至少一個目的地後即可建立備份。</p> @endif
    </section>
    <section class="rounded border bg-white p-5">
        <div class="flex items-center justify-between"><h2 class="text-lg font-semibold">備份歷史</h2>
        <a class="text-indigo-700" href="{{ route('admin.backups.index') }}">重新整理</a></div>
        @forelse($runs as $run)
        <article class="mt-3 space-y-1 border-t pt-3">
            <h3 class="font-semibold">{{ $run['created_at'] }} · {{ $statusLabels[$run['status']] }}</h3>
            <p class="text-sm">批次 {{ $run['id'] }} · 保留至 {{ $run['expires'] }}</p>
            @isset($run['month_end'])<p>{{ $run['month_end'] }} 月底保留版</p>@endisset
            @if(in_array('verified', array_column($run['destinations'], 'status'), true))
            <form method="post" action="{{ route('admin.backups.extend', $run['id']) }}">@csrf @method('PUT')
                <label>延長至 <input type="date" name="until" required></label><button class="text-indigo-700 underline">延長保留</button></form>
            @endif
            @isset($run['finished_at'])<p class="text-sm">工作結束 {{ $run['finished_at'] }}</p>@endisset
            @isset($run['data_at'])<p class="text-sm">資料時間 {{ $run['data_at'] }}</p>@endisset
            @isset($run['error'])<p role="alert">{{ $run['error'] }}</p>@endisset
            @foreach($run['destinations'] as $item)
            <p>{{ $item['name'] }} · {{ $statusLabels[$item['status']] }}
                · {{ ['full' => '完整', 'base' => '完整 Base', 'differential' => '累積差異'][$item['type'] ?? $run['mode'] ?? 'full'] }}
                @isset($item['base_id']) · Base {{ $item['base_id'] }} @endisset
                @isset($item['base_reason']) · {{ $item['base_reason'] }} @endisset
                @isset($item['required_until']) · 相依還原點所需，至少保留至 {{ $item['required_until'] }} @endisset
                @isset($run['bytes']) · {{ number_format($item['bytes'] ?? $run['bytes']) }} bytes @endisset
                @isset($item['error']) · {{ $item['error'] }} @endisset
                @if($item['status'] === 'verified')
                <a class="text-indigo-700 underline" href="{{ route('admin.backups.download', [$run['id'], $item['id']]) }}">下載本次密文</a>
                <a class="ml-2 text-indigo-700 underline" href="{{ route('admin.backups.receipt', [$run['id'], $item['id']]) }}">下載驗證清單</a>
                @if(!isset($item['base_id']) || ($byId[$item['base_id']]['destinations'][$item['id']]['status'] ?? null) === 'verified')
                <a class="ml-2 text-indigo-700 underline" href="{{ route('admin.backups.restore-set', [$run['id'], $item['id']]) }}">下載還原組</a>
                @else · 還原組缺少可用 Base @endif
                @endif
            </p>
            @endforeach
            @if(($run['can_retry'] ?? false) && in_array($run['status'], ['partial', 'failed'], true))
            <form method="post" action="{{ route('admin.backups.retry', $run['id']) }}">@csrf
                <button class="text-indigo-700 underline">重傳失敗目的地</button>
            </form>
            @endif
        </article>
        @empty <p class="mt-3">尚無備份紀錄。</p> @endforelse
    </section>
    <section class="rounded border bg-white p-5">
        <h2 class="text-lg font-semibold">排程備份（台北時間）</h2>
        @foreach([...$schedules, null] as $s)
        <details class="mt-3 rounded border p-3">
            <summary>{{ $s ? $s['name'].' · '.($s['enabled'] ? implode('、', $s['preview']) : '已暫停') : '新增排程' }}</summary>
            <form class="mt-3 grid gap-3 md:grid-cols-3" method="post" action="{{ $s ? route('admin.backups.schedules.update', $s['id']) : route('admin.backups.schedules.create') }}">
                @csrf @if($s) @method('PUT') @endif
                <label>排程名稱 <input name="name" value="{{ $s['name'] ?? '' }}" maxlength="80" required></label>
                <label>操作 <select name="mode">@foreach(['differential'=>'差異備份','base'=>'更新 Base','full'=>'完整備份'] as $v=>$label)<option value="{{ $v }}" @selected(($s['mode'] ?? '') === $v)>{{ $label }}</option>@endforeach</select></label>
                <label>週期 <select name="frequency"><option value="">預設（更新 Base 每週，其餘每 12 小時）</option>@foreach(['twice'=>'每 12 小時','daily'=>'每天','weekly'=>'每週'] as $v=>$label)<option value="{{ $v }}" @selected(($s['frequency'] ?? '') === $v)>{{ $label }}</option>@endforeach</select></label>
                <label>時間（每 5 分鐘一格） <input type="time" step="300" name="time" value="{{ $s['time'] ?? '02:00' }}" required></label>
                <label>每週執行日 <select name="weekday">@foreach(['日','一','二','三','四','五','六'] as $v=>$label)<option value="{{ $v }}" @selected((int)($s['weekday'] ?? 0) === $v)>星期{{ $label }}</option>@endforeach</select></label>
                <fieldset><legend>目的地</legend>@foreach($destinations as $d) @if($d['enabled'] ?? true)<label class="block"><input type="checkbox" name="destinations[]" value="{{ $d['id'] }}" @checked(in_array($d['id'], $s['destinations'] ?? [], true))> {{ $d['name'] }}</label>@endif @endforeach</fieldset>
                <button class="rounded bg-slate-700 p-2 text-white">儲存排程</button>
            </form>
            @if($s)<form method="post" class="mt-2" action="{{ route('admin.backups.schedules.toggle',$s['id']) }}">@csrf @method('PUT')<input type="hidden" name="enabled" value="{{ $s['enabled'] ? 0 : 1 }}"><button class="text-indigo-700 underline">{{ $s['enabled'] ? '暫停排程' : '恢復排程' }}</button></form>@endif
        </details>
        @endforeach
        @if(!config('backup.operations_email'))<p class="mt-2 text-amber-800">尚未設定維運群組信箱。失敗通知會保留待寄。</p>@endif
        @foreach(array_slice($slots, 0, 20) as $slot)
        <p class="mt-2">{{ $slot['name'] }} · {{ \Carbon\Carbon::parse($slot['due'])->tz('Asia/Taipei')->format('Y-m-d H:i') }}
            · {{ ['verified'=>'已驗證','failed'=>'重試已用盡','pending'=>'等待執行'][$slot['status']] }} · 第 {{ $slot['attempt'] }} 次
            @if($slot['missed']) · 略過 {{ $slot['missed'] }} 個較早時段 @endif
            @if(isset($slot['last_error'])) · 上次失敗原因：{{ $slot['last_error'] }} @endif
            @if($slot['notices']) · 待寄 {{ count($slot['notices']) }} 則通知 @endif
        </p>
        @endforeach
    </section>
    <section class="rounded border bg-white p-5">
        <h2 class="text-lg font-semibold">到期清理</h2>
        <form method="post" action="{{ route('admin.backups.cleanup.preview') }}">@csrf<button class="text-indigo-700 underline">建立清理預覽</button></form>
        @foreach($cleanupBatches as $batch)
        <details class="mt-2"><summary>{{ $batch['created_at'] }} · {{ count($batch['items']) }} 項 · {{ ['preview'=>'待核准','approved'=>'待續辦','complete'=>'已結案'][$batch['status']] }}</summary>
        @isset($batch['approved_by'])<p>核准人 #{{ $batch['approved_by'] }} · {{ $batch['approved_at'] }}</p>@endisset
        @foreach($batch['items'] as $entry)<p>{{ $entry['name'] }} · {{ $entry['run'] }} · 到期 {{ $entry['expires'] }} · 約 {{ number_format($entry['bytes']) }} bytes · Base {{ $entry['base'] ?? '無' }} · {{ ['pending'=>'待執行','retry'=>'遠端操作待重試','cleaned'=>'已清理'][$entry['result']] ?? $entry['result'] }}</p>@endforeach
        @if($batch['items'] && $batch['status'] !== 'complete')
        <form method="post" action="{{ route('admin.backups.cleanup.approve',$batch['id']) }}">@csrf <label><input type="checkbox" name="confirm" value="1" required> 我已核對本批清單</label> <button class="text-red-700 underline">核准並執行本批清理</button></form>
        @endif</details>
        @endforeach
    </section>
</div>
@endsection
