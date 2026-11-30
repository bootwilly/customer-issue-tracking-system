@extends('layouts.app')
@section('title', '確認批次改派')
@section('content')
    <h1 class="mb-3 text-xl font-bold">確認批次改派</h1>
    <section class="space-y-3 rounded-lg bg-white p-4 shadow-sm">
        <p>{{ $roleLabel }} · {{ $oldName }} → {{ $newName }} · 共 {{ count($rows) }} 張</p>
        <p>交接原因：{{ $reason }}</p>
        <details><summary class="cursor-pointer">核對選取工作（{{ count($rows) }}）</summary>
            <ul>@foreach ($rows as $row)<li>{{ $row['no'] }} · {{ $row['title'] }} · {{ $row['status'] }} · {{ $row['work'] }}</li>@endforeach</ul>
        </details>
        <form method="POST" action="{{ route('pm.handovers.confirm') }}" class="flex items-center gap-3">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button class="rounded bg-indigo-600 px-3 py-2 text-white">確認改派 {{ count($rows) }} 張</button>
            <a href="{{ route('pm.handovers.index', compact('scope','role','owner')) }}" class="text-indigo-700">重新選取</a>
        </form>
    </section>
@endsection
