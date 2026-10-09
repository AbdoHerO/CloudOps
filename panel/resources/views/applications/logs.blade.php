@extends('layouts.app')
@section('title', $application->label().' logs')
@section('content')
@include('applications._header', ['agentError' => null])

<div class="card">
    <div class="card-head flex-wrap">
        <nav class="segmented" aria-label="Log source">
            @foreach ($sources as $key => $label)
                <a href="{{ route('logs.show', ['application' => $application, 'source' => $key]) }}" @if ($key === $source) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="flex items-center gap-2">
            <a class="btn btn-ghost btn-sm" href="{{ route('deployments.index', $application) }}"><x-icon name="rocket" :size="14" /> Deployment logs</a>
            <a class="btn btn-secondary btn-sm" href="{{ route('logs.show', ['application' => $application, 'source' => $source]) }}"><x-icon name="refresh-cw" :size="14" /> Refresh</a>
        </div>
    </div>
    <div class="card-pad">
        @if ($agentError)
            <x-alert tone="bad" title="The log could not be read.">{{ $agentError }}</x-alert>
        @elseif ($log && count($log['lines']) === 0)
            <x-empty icon="scroll-text" title="Nothing logged yet">This log is empty. Entries appear here as soon as the website writes them.</x-empty>
        @elseif ($log)
            <p class="mb-3 flex items-center gap-2 text-xs muted"><x-icon name="shield-check" :size="14" /> The last {{ count($log['lines']) }} line(s){{ $log['truncated'] ? ', older lines not shown' : '' }}. Passwords and keys from the website's settings are hidden.</p>
            <pre class="log" tabindex="0" aria-label="{{ $sources[$source] }} log">{{ implode("\n", $log['lines']) }}</pre>
        @endif
    </div>
</div>
@endsection
