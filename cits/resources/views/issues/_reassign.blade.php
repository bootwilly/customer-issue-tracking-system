<details class="mt-1">
    <summary class="cursor-pointer text-sm text-indigo-700">{{ $assignment['owner'] === null ? '預先指派' : '改派' }} {{ $wf->lookupLabel('role_label', $role) }}</summary>
    @if ($assignment['users']->isEmpty())
        <p class="mt-2 text-xs text-slate-500">目前沒有其他符合資格的專案成員。</p>
    @else
        <form method="POST" action="{{ route('issues.reassign', $issue->id) }}" class="mt-2 space-y-2 text-sm">
            @csrf
            <input type="hidden" name="role" value="{{ $role }}">
            <input type="hidden" name="previous_id" value="{{ $assignment['owner'] }}">
            @if ($assignment['task'] !== null)<input type="hidden" name="task_id" value="{{ $assignment['task'] }}">@endif
            <label class="block">新負責人
                <select name="user_id" required class="{{ $input }}">
                    <option value="">選擇專案成員</option>
                    @foreach ($assignment['users'] as $candidate)
                        <option value="{{ $candidate->id }}">{{ $candidate->name }}（{{ $candidate->account }}）</option>
                    @endforeach
                </select>
            </label>
            <label class="block">改派原因<textarea name="reason" rows="2" maxlength="500" required class="{{ $input }}"></textarea></label>
            <button class="{{ $btn }} bg-indigo-600">確認指派</button>
        </form>
    @endif
</details>
