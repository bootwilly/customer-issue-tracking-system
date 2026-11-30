@extends('layouts.app')
@section('title', '批次改派')
@section('content')
    <a href="{{ route('pm.index', ['itab' => $scope]) }}#internal-issues" class="text-sm text-indigo-700">← {{ $scope === 'close' ? '結案收尾' : '內部問題清單' }}</a>
    <h1 class="my-3 text-xl font-bold">{{ $scope === 'close' ? '收尾工作' : '內部問題' }}批次改派</h1>
    <section class="space-y-4 rounded-lg bg-white p-4 shadow-sm">
        <nav aria-label="交接角色" class="flex gap-3">
            @foreach ($roleLabels as $code => $text)
                <a href="{{ route('pm.handovers.index', ['scope' => $scope, 'role' => $code]) }}"
                   @if ($code === $role) aria-current="page" @endif
                   @class(['rounded border px-3 py-1', 'bg-indigo-600 text-white' => $code === $role])>{{ $text }}</a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('pm.handovers.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="scope" value="{{ $scope }}"><input type="hidden" name="role" value="{{ $role }}">
            <label>原負責人
                <select name="owner" required class="rounded border-slate-300">
                    <option value="">選擇人員</option>
                    @foreach ($owners as $id => $name)<option value="{{ $id }}" @selected($owner === (int) $id)>{{ $name }}</option>@endforeach
                </select>
            </label>
            <button class="rounded border px-3 py-1">查詢工作</button>
        </form>
        @if (! $rows)
            <p>{{ $owners->isEmpty() ? '目前沒有可交接的工作。' : '請選擇原負責人查詢工作。' }}</p>
        @else
            <form method="POST" action="{{ route('pm.handovers.preview') }}" class="space-y-3"
                  x-data="{
                    rows: {{ Illuminate\Support\Js::from(array_values($rows)) }}, selected: [], page: 1, size: 20,
                    get pages() { return Math.ceil(this.rows.length / this.size) },
                    get visible() { return this.rows.slice((this.page - 1) * this.size, this.page * this.size) },
                    get checkedPage() { return this.visible.every(row => this.selected.includes(row.id)) },
                    selectPage(on) {
                        const ids = this.visible.map(row => row.id);
                        this.selected = on ? [...new Set([...this.selected, ...ids])] : this.selected.filter(id => !ids.includes(id))
                    }
                  }">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <input type="hidden" name="selected" :value="JSON.stringify(selected)">
                <div class="flex flex-wrap items-center gap-3">
                    <strong>{{ $owners[$owner] }} · {{ $roleLabel }}</strong>
                    <span aria-live="polite">已選 <span x-text="selected.length">0</span> 張</span>
                    <button type="button" class="text-indigo-700" @click="selected = rows.map(row => row.id)">選取全部符合的 {{ count($rows) }} 張</button>
                    <button type="button" @click="selected = []">清除選取</button>
                </div>
                <table class="w-full text-left text-sm">
                    <thead><tr><th><label><input type="checkbox" :checked="checkedPage" @change="selectPage($event.target.checked)"> 本頁</label></th><th>單號</th><th>標題</th><th>狀態</th><th>工作</th></tr></thead>
                    <tbody><template x-for="row in visible" :key="row.id">
                        <tr class="border-t"><td class="py-2"><input type="checkbox" :aria-label="'選取 '+row.no" :value="row.id" x-model.number="selected"></td>
                            <td x-text="row.no"></td><td x-text="row.title"></td><td x-text="row.status"></td><td x-text="row.work"></td></tr>
                    </template></tbody>
                </table>
                <nav aria-label="交接工作分頁" class="flex gap-3">
                    <button type="button" :disabled="page === 1" @click="page--">上一頁</button>
                    <span>第 <span x-text="page"></span> / <span x-text="pages"></span> 頁</span>
                    <button type="button" :disabled="page === pages" @click="page++">下一頁</button>
                </nav>
                @if ($targets->isEmpty())
                    <p>目前沒有其他符合資格的接手人員。</p>
                @else
                    <label class="block">新負責人
                        <select name="next" required class="rounded border-slate-300"><option value="">選擇人員</option>
                            @foreach ($targets as $target)<option value="{{ $target->id }}">{{ $target->name }}（{{ $target->account }}）</option>@endforeach
                        </select>
                    </label>
                    <label class="block">交接原因<textarea name="reason" maxlength="500" required rows="2" class="block w-full rounded border-slate-300"></textarea></label>
                    <button :disabled="!selected.length" class="rounded bg-indigo-600 px-3 py-2 text-white disabled:opacity-50">預覽改派</button>
                @endif
            </form>
        @endif
    </section>
@endsection
