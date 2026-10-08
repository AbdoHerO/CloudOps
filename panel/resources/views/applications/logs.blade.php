@extends('layouts.app')
@section('title', $application->label().' logs')
@section('content')
@include('applications._header', ['agentError' => null])

<section class="card">
    <p>
        @foreach ($sources as $key => $label)
            @if ($key === $source)
                <span class="pill good">{{ $label }}</span>
            @else
                <a class="pill" href="{{ route('logs.show', ['application' => $application, 'source' => $key]) }}">{{ $label }}</a>
            @endif
        @endforeach
        <a class="pill" href="{{ route('deployments.index', $application) }}">Deployment logs</a>
    </p>
    @if ($agentError)
        <p class="bad">The log could not be read: {{ $agentError }}</p>
    @elseif ($log && count($log['lines']) === 0)
        <p class="muted">Empty.</p>
    @elseif ($log)
        <p class="muted">The last {{ count($log['lines']) }} line(s){{ $log['truncated'] ? ' (older lines not shown)' : '' }}. Secret values from the application's .env are masked by the agent.</p>
        <pre class="log">{{ implode("\n", $log['lines']) }}</pre>
    @endif
</section>
@endsection
