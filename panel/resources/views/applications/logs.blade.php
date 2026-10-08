@extends('layouts.app')
@section('title', $application->slug.' logs')
@section('content')
<h1>Logs <span class="muted">of <a href="{{ route('applications.show', $application) }}">{{ $application->slug }}</a></span></h1>

<section class="card">
    <p>
        @foreach ($sources as $key => $label)
            @if ($key === $source)
                <span class="pill good">{{ $label }}</span>
            @else
                <a class="pill" href="{{ route('logs.show', ['application' => $application, 'source' => $key]) }}">{{ $label }}</a>
            @endif
        @endforeach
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
