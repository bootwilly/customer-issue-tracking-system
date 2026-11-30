@extends('layouts.app')
@section('title', '批次改派結果')
@section('content')
    <h1 class="mb-3 text-xl font-bold">批次改派結果</h1>
    <section class="space-y-3 rounded-lg bg-white p-4 shadow-sm">
        <p>{{ $roleLabel }} · {{ $oldName }} → {{ $newName }}</p>
        <p>交接原因：{{ $reason }}</p>
        <strong>成功 {{ count($rows) }} 張</strong>
        <ul>@foreach ($rows as $row)<li><a class="text-indigo-700" href="{{ route('issues.show', $row['id']) }}">{{ $row['no'] }}</a> · {{ $row['work'] }}</li>@endforeach</ul>
        @if ($skipped)
            <strong>略過 {{ count($skipped) }} 張</strong>
            <ul>@foreach ($skipped as $row)<li>{{ $row['no'] }} · {{ $row['reason'] }}</li>@endforeach</ul>
        @endif
    </section>
@endsection
