@extends('layouts.app', $running ? ['refresh' => 5] : [])
@section('title', 'Deployment #'.$deployment->id)
@section('content')
<h1>Deployment #{{ $deployment->id }} <span class="muted">of <a href="{{ route('applications.show', $deployment->application) }}">{{ $deployment->application->slug }}</a></span></h1>

<section class="card">
    <p>
        <span @class(['pill', 'good' => $deployment->status === 'successful', 'bad' => in_array($deployment->status, ['failed', 'rolled_back'], true), 'wait' => $running])>{{ $deployment->status }}</span>
        {{ $deployment->trigger }} by {{ $deployment->requested_by }} · ref <span class="mono">{{ $deployment->ref }}</span>
        @if ($deployment->commit) · commit <span class="mono">{{ substr($deployment->commit, 0, 12) }}</span>@endif
        @if ($deployment->release) · release <span class="mono">{{ $deployment->release }}</span>@endif
        @if ($deployment->migrate) · with migrations @endif
    </p>
    @if ($running)
        <p class="muted">This page refreshes every 5 seconds until the deployment ends.</p>
    @endif
    @if ($deployment->status === 'rolled_back')
        <p class="bad">The release went live, failed its health check and the previous release was put back automatically.</p>
    @elseif ($deployment->status === 'failed')
        <p class="bad">The release never went live; the site kept running the previous release.</p>
    @endif
    @if ($deployment->error_step)
        <p class="bad">Failed step: <span class="mono">{{ $deployment->error_step }}</span> — {{ $deployment->error_message }}</p>
    @endif
</section>

@if ($deployment->steps)
<section class="card">
    <h2>Steps</h2>
    <table>
        <thead><tr><th>Step</th><th>Status</th><th>Time</th><th>Detail</th></tr></thead>
        <tbody>
        @foreach ($deployment->steps as $step)
            <tr>
                <td class="mono">{{ $step['name'] }}</td>
                <td><span @class(['pill', 'good' => $step['status'] === 'ok', 'bad' => $step['status'] === 'failed'])>{{ $step['status'] }}</span></td>
                <td>{{ number_format($step['duration_ms'] / 1000, 1) }} s</td>
                <td><pre class="wrap small">{{ $step['detail'] ?? '' }}</pre></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endif

<section class="card">
    <h2>Log</h2>
    @if ($agentError)
        <p class="bad">The log could not be read: {{ $agentError }}</p>
    @elseif (count($log) === 0)
        <p class="muted">No log yet.</p>
    @else
        <p class="muted">Secret values from the application's .env are masked by the agent.</p>
        <pre class="log">{{ implode("\n", $log) }}</pre>
    @endif
</section>
@endsection
