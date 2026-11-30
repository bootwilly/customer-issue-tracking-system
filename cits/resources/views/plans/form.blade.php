<form method="POST" action="{{ route('plans.change', [$plan->id, $operation]) }}" class="my-2 flex flex-wrap items-end gap-3 rounded border bg-white p-3">
    @csrf
    <input type="hidden" name="revision" value="{{ $plan->revision }}">
    @foreach ($fields as $key => $field)
        @php([$label, $type] = $field)
        @if ($type === 'hidden')
            <input type="hidden" name="{{ $key }}" value="{{ $field[2] }}">
        @else
            <label class="grid gap-1 text-sm">{{ $label }}
                @if ($type === 'select' || $type === 'optional')
                    <select name="{{ $key }}" class="rounded border p-1" @required($type === 'select')>
                        <option value="">請選擇</option>
                        @foreach ($field[2] as $value => $caption)
                            <option value="{{ $value }}" @selected((string)($field[3] ?? '') === (string)$value)>{{ $caption }}</option>
                        @endforeach
                    </select>
                @else
                    <input class="rounded border p-1" type="{{ $type }}" name="{{ $key }}" value="{{ $field[2] ?? '' }}" @required($field[3] ?? false)>
                @endif
            </label>
        @endif
    @endforeach
    <button class="rounded bg-indigo-700 px-3 py-1 text-sm text-white">{{ $submit }}</button>
</form>
