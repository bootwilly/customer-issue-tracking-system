@use('App\Support\DevelopmentBrief', 'Brief')
@php
    $brief = $developmentBrief;
    $retry = (string) old('_brief_issue') === (string) $issue->id;
    $editing = $canEditBrief && ($retry || !$brief);
    $values = $retry ? old() : ($brief ?? Brief::emptyPayload());
@endphp
<section id="development-brief" class="{{ $card }} mb-4 space-y-3" x-data="{ editing: @js($editing) }">
    <div class="flex flex-wrap items-center gap-3">
        <h2 class="font-semibold">開發資料</h2>
        <span>{{ $brief ? Brief::STATES[$brief['state']].' · 第 '.$brief['revision'].' 版' : '尚未登錄' }}</span>
        @if ($canEditBrief)
            <button type="button" class="text-indigo-700 underline" x-show="!editing" @click="editing = true">編輯開發資料</button>
        @endif
    </div>
    @if ($brief)
        <p class="text-sm text-slate-600">最後更新：{{ $brief['updated_by'] }} · {{ $brief['updated_at'] }}
            @if ($brief['confirmed_at'])｜交付確認：{{ $brief['confirmed_by'] }} · {{ $brief['confirmed_at'] }}@endif
        </p>
        <div x-show="!editing" class="space-y-3 text-sm">
            <dl class="grid gap-2 md:grid-cols-2">
                <div><dt class="text-slate-500">任務類型</dt><dd>{{ Brief::TASKS[$brief['task_type']] ?? '—' }}</dd></div>
                @foreach (Brief::TARGET as $field => $label)
                    <div><dt class="text-slate-500">{{ $label }}</dt><dd>{{ $brief['target'][$field] ?? '—' }}</dd></div>
                @endforeach
                @foreach (Brief::TEXT as $field => $label)
                    <div><dt class="text-slate-500">{{ $label }}</dt><dd class="whitespace-pre-line">{{ $brief[$field] ?? '—' }}</dd></div>
                @endforeach
            </dl>
            @foreach ($brief['acceptance_cases'] as $case)
                <div class="border-t pt-2"><strong>驗收 {{ $case['id'] }}</strong>
                    @foreach (Brief::CASE_FIELDS as $field => $label)<p class="whitespace-pre-line">{{ $label }}：{{ $case[$field] ?? '—' }}</p>@endforeach
                </div>
            @endforeach
            @foreach ($brief['questions'] as $q)
                <div class="border-t pt-2"><strong>{{ $q['id'] }} · {{ Brief::ANSWERS[$q['status']] }} · {{ $q['blocking'] ? '阻擋交付' : '可延後' }}</strong>
                    @foreach (Brief::QUESTION_FIELDS as $field => $label)
                        @if (filled($q[$field] ?? null))<p class="whitespace-pre-line">{{ $label }}：{{ $q[$field] }}</p>@endif
                    @endforeach
                </div>
            @endforeach
            @foreach ($brief['references'] as $ref)
                @if ($ref['url'])<a class="text-indigo-700 underline" href="{{ $ref['url'] }}">{{ $ref['label'] }}</a>
                @else <p>{{ $ref['label'] }}</p>@endif
            @endforeach
        </div>
    @endif

    @if ($canEditBrief)
        @php
            $cases = $values['acceptance_cases'] ?? [];
            $questions = $values['questions'] ?? [];
            $selected = $retry ? old('references', []) : ($issue->development_brief['references'] ?? []);
        @endphp
        <form x-cloak x-show="editing" method="POST" action="{{ route('dev.brief.save', $issue->id) }}" class="space-y-3"
              x-data="{ cases: @js(array_values(is_array($cases) ? $cases : [])), questions: @js(array_values(is_array($questions) ? $questions : [])),
                nextId(rows, prefix) { let n = 1; while (rows.some(r => r.id === prefix + n)) n++; return prefix + n; } }">
            @csrf @method('PUT')
            <input type="hidden" name="_brief_issue" value="{{ $issue->id }}">
            <input type="hidden" name="revision" value="{{ $retry ? old('revision') : ($brief['revision'] ?? 0) }}">
            @if ($retry && $errors->any())
                <ul class="text-sm text-red-700">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
            @endif
            <div class="grid gap-3 md:grid-cols-2">
                <label>任務類型<select name="task_type" class="{{ $input }}"><option value="">請選擇</option>
                    @foreach (Brief::TASKS as $key => $label)<option value="{{ $key }}" @selected(($values['task_type'] ?? null) === $key)>{{ $label }}</option>@endforeach
                </select></label>
                @foreach (Brief::TARGET as $field => $label)
                    <label>{{ $label }}<input class="{{ $input }}" name="target[{{ $field }}]" value="{{ $values['target'][$field] ?? '' }}"></label>
                @endforeach
                @foreach (Brief::TEXT as $field => $label)
                    <label>{{ $label }}<textarea class="{{ $input }}" rows="2" name="{{ $field }}">{{ $values[$field] ?? '' }}</textarea></label>
                @endforeach
            </div>
            <fieldset class="space-y-2"><legend class="font-medium">驗收案例</legend>
                <template x-for="(row, i) in cases" :key="row.id">
                    <div class="grid gap-2 border-t pt-2 md:grid-cols-3">
                        <div class="md:col-span-3"><strong x-text="row.id"></strong>
                            <input type="hidden" :name="'acceptance_cases['+i+'][id]'" :value="row.id">
                            <button type="button" @click="cases.splice(i,1)" class="text-slate-600 underline">移除案例</button>
                        </div>
                        @foreach (Brief::CASE_FIELDS as $field => $label)
                            <label>{{ $label }}<textarea class="{{ $input }}" :name="'acceptance_cases['+i+'][{{ $field }}]'" x-model="row.{{ $field }}"></textarea></label>
                        @endforeach
                    </div>
                </template>
                <button type="button" class="text-indigo-700 underline" @click="cases.push({id: nextId(cases,'A'), given:'', when:'', then:''})">新增驗收案例</button>
            </fieldset>
            <fieldset class="space-y-2"><legend class="font-medium">待確認問題</legend>
                <template x-for="(row, i) in questions" :key="row.id">
                    <div class="grid gap-2 border-t pt-2 md:grid-cols-2">
                        <div class="flex flex-wrap items-center gap-3 md:col-span-2"><strong x-text="row.id"></strong>
                            <input type="hidden" :name="'questions['+i+'][id]'" :value="row.id">
                            <label>回答狀態 <select class="rounded" :name="'questions['+i+'][status]'" x-model="row.status">
                                @foreach (Brief::ANSWERS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                            </select></label>
                            <label><input type="checkbox" :checked="Number(row.blocking) === 1" @change="row.blocking = $event.target.checked"> 阻擋交付</label>
                            <input type="hidden" :name="'questions['+i+'][blocking]'" :value="Number(row.blocking) ? 1 : 0">
                            <button type="button" @click="questions.splice(i,1)" class="text-slate-600 underline">移除問題</button>
                        </div>
                        @foreach (Brief::QUESTION_FIELDS as $field => $label)
                            <label>{{ $label }}<textarea class="{{ $input }}" :name="'questions['+i+'][{{ $field }}]'" x-model="row.{{ $field }}"></textarea></label>
                        @endforeach
                    </div>
                </template>
                <button type="button" class="text-indigo-700 underline" @click="questions.push({id: nextId(questions,'Q'), status:'open', blocking:true, question:'', asked_to:'', answer:'', source:'', defer_reason:''})">新增提問</button>
            </fieldset>
            <fieldset><legend class="font-medium">參考來源</legend>
                @foreach ($briefSources as $key => $ref)
                    <label class="mr-3"><input type="checkbox" name="references[]" value="{{ $key }}" @checked(in_array($key, (array) $selected, true))> {{ $ref['label'] }}</label>
                @endforeach
                <label class="mt-2 block">其他來源名稱（每行一筆）
                    <textarea class="{{ $input }}" name="reference_notes">{{ $retry ? old('reference_notes') : ($issue->development_brief['reference_notes'] ?? '') }}</textarea>
                </label>
            </fieldset>
            <p class="text-sm text-slate-600">確認前請將採用答案寫回規則與驗收案例。儲存未答的阻擋題會進入「待釐清」。</p>
            <button class="{{ $btn }} bg-slate-600" name="intent" value="save">儲存開發資料</button>
            <button class="{{ $btn }} bg-indigo-700" name="intent" value="confirm">確認可交付 Agent</button>
        </form>
    @endif
</section>
