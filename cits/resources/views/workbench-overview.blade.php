@extends('layouts.app')
@section('title', '跨專案工作台')
@section('content')
    @php
        $sort = $filters['sort'] ?? 'date';
        $dir = $filters['dir'] ?? ($tab === 'watch' && $sort === 'date' ? 'desc' : 'asc');
        $sortUrl = fn ($column) => route('overview', array_merge($filters, [
            'sort' => $column, 'dir' => $sort === $column && $dir === 'asc' ? 'desc' : 'asc', 'page' => 1,
        ]));
        $lastGroup = null;
    @endphp
    <h1 class="mb-4 text-xl font-semibold">跨專案工作台</h1>
    <nav aria-label="工作清單" class="mb-4 flex flex-wrap gap-2">
        @foreach ($tabs as $key => $name)
            @php
                $next = array_merge($filters, ['tab' => $key, 'page' => 1]);
                if (!in_array($key, ['todo', 'schedule'], true)) {
                    $next = \Illuminate\Support\Arr::except($next, ['date', 'from', 'to']);
                }
                if ($key === 'schedule' && ($next['date'] ?? '') === 'undated') { unset($next['date']); }
                if ($key !== $tab) { unset($next['sort'], $next['dir']); }
            @endphp
            <a href="{{ route('overview', $next) }}" @if ($key === $tab) aria-current="page" @endif
               class="rounded-md px-3 py-2 text-sm {{ $key === $tab ? 'bg-indigo-600 text-white' : 'border bg-white' }}">
                {{ $name }} <span class="tabular-nums">{{ $counts[$key] }}</span>
            </a>
        @endforeach
    </nav>
    <form method="GET" action="{{ route('overview') }}" class="mb-4 flex flex-wrap items-end gap-3 rounded-lg border bg-white p-4 text-sm">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <input type="hidden" name="sort" value="{{ $sort }}">
        <input type="hidden" name="dir" value="{{ $dir }}">
        <details class="relative">
            <summary class="cursor-pointer rounded border px-3 py-2">專案（{{ isset($filters['projects']) ? '已選 '.count($filters['projects']) : '全部' }}）</summary>
            <fieldset class="absolute z-10 max-h-64 min-w-48 overflow-auto rounded border bg-white p-3 shadow">
                <legend class="sr-only">專案篩選，全部留白表示所有專案</legend>
                @foreach ($projects as $project)
                    <label class="block whitespace-nowrap py-1"><input type="checkbox" name="projects[]" value="{{ $project->id }}"
                        @checked(in_array($project->id, $filters['projects'] ?? []))> {{ $project->name }}</label>
                @endforeach
            </fieldset>
        </details>
        <label>搜尋<input type="search" name="q" maxlength="150" value="{{ $filters['q'] ?? '' }}" placeholder="單號、標題、會議或事項"
            class="mt-1 block rounded border px-2 py-1"></label>
        @foreach (['action' => ['工作類型', $actions], 'status' => ['狀態', $statuses]] as $field => [$label, $options])
            <label>{{ $label }}<select class="mt-1 block rounded border px-2 py-1" name="{{ $field }}">
                <option value="">全部</option>
                @if (isset($filters[$field]) && !isset($options[$filters[$field]]))
                    <option selected value="{{ $filters[$field] }}">目前條件（無符合項目）</option>
                @endif
                @foreach ($options as $value => $text)
                    <option value="{{ $value }}" @selected(($filters[$field] ?? '') === $value)>{{ $text }}</option>
                @endforeach
            </select></label>
        @endforeach
        @if (in_array($tab, ['todo', 'schedule'], true))
            <label>工作日期<select class="mt-1 block rounded border px-2 py-1" name="date">
                @foreach (['' => '全部', 'overdue' => '已逾期', 'today' => '今天', 'range' => '自訂區間'] + ($tab === 'todo' ? ['undated' => '未排日期'] : []) as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['date'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>區間起日<input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="mt-1 block rounded border px-2 py-1"></label>
            <label>區間迄日<input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="mt-1 block rounded border px-2 py-1"></label>
        @endif
        <button class="rounded bg-indigo-600 px-4 py-2 text-white">套用</button>
        <a href="{{ route('overview', ['tab' => $tab]) }}" class="px-2 py-2 text-indigo-700">清除條件</a>
    </form>
    @if ($rows->isEmpty())
        <x-empty>{{ $projects->isEmpty() ? '目前沒有可使用的專案。' : '此頁沒有符合條件的工作。' }}</x-empty>
    @else
        <div class="overflow-x-auto rounded-lg border bg-white">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-100"><tr>
                    <th class="p-2" aria-sort="{{ $sort === 'project' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><a href="{{ $sortUrl('project') }}">專案 {{ $sort === 'project' ? ($dir === 'asc' ? '↑' : '↓') : '↕' }}</a></th>
                    <th class="p-2">工作</th><th class="p-2">單號或會議／標題</th><th class="p-2">狀態</th>
                    <th class="p-2" aria-sort="{{ $sort === 'date' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><a href="{{ $sortUrl('date') }}">{{ $tab === 'watch' ? '最近更新' : '工作日期' }} {{ $sort === 'date' ? ($dir === 'asc' ? '↑' : '↓') : '↕' }}</a></th>
                </tr></thead>
                <tbody class="divide-y">
                    @foreach ($rows as $row)
                        @if ($tab === 'schedule' && $sort === 'date' && $lastGroup !== $row->work_date)
                            <tr class="bg-slate-50"><th colspan="5" class="p-2">{{ $row->work_date }}</th></tr>
                            @php($lastGroup = $row->work_date)
                        @endif
                        <tr>
                            <td class="p-2">{{ $row->project_name }}</td><td class="p-2">{{ $row->label }}</td>
                            <td class="p-2"><form method="POST" action="{{ route('overview.open', $filters) }}">
                                @csrf
                                <input type="hidden" name="project_id" value="{{ $row->project_id }}">
                                <input type="hidden" name="id" value="{{ $row->id }}">
                                <input type="hidden" name="item_action" value="{{ $row->action }}">
                                <button class="text-left text-indigo-700 hover:underline"><span class="block text-xs">{{ $row->reference }}</span>{{ $row->title }}</button>
                            </form></td>
                            <td class="p-2">{{ $row->statusName }}</td>
                            <td class="p-2">@if ($tab === 'watch') {{ tw($row->activity_at) }}
                                @elseif ($row->work_date) <span class="block text-xs">{{ $row->dateLabel }}</span>{{ $row->work_date }} <strong>{{ $row->dateFlag }}</strong>
                                @else 未排日期 @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="mt-3">{{ $rows->links() }}</div>
@endsection
