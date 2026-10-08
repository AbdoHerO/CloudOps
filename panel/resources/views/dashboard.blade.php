@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<h1>Dashboard</h1>

<section class="card">
    <h2>Server</h2>
    @if ($agentError)
        <p class="bad">The agent is not reachable: {{ $agentError }}</p>
    @elseif ($host)
        <p>
            Agent {{ $host['agent_version'] }} ·
            {{ $host['os']['id'] }} {{ $host['os']['version_id'] }} ({{ $host['os']['arch'] }}) ·
            @if ($host['ready']) <span class="good">ready</span> @else <span class="bad">not ready</span> @endif
        </p>
        <table>
            <thead><tr><th>Check</th><th>Status</th><th>Detail</th></tr></thead>
            <tbody>
            @foreach ($host['checks'] as $check)
                <tr>
                    <td>{{ $check['name'] }}@if (! $check['required']) <span class="muted">(info)</span>@endif</td>
                    <td><span @class(['pill', 'good' => $check['status'] === 'ok', 'bad' => $check['status'] !== 'ok' && $check['required']])>{{ $check['status'] }}</span></td>
                    <td class="muted">{{ $check['detail'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</section>

@if ($capacity)
<section class="card">
    <h2>Capacity</h2>
    @foreach ($capacity['warnings'] as $warning)
        <p class="warn">{{ $warning }}</p>
    @endforeach
    <div class="grid">
        <div class="stat"><span class="muted">Applications</span><strong>{{ $capacity['applications']['count'] }} / {{ $capacity['applications']['limit'] }}</strong></div>
        <div class="stat"><span class="muted">Queue workers</span><strong>{{ $capacity['workers']['count'] }} / {{ $capacity['workers']['limit'] }}</strong></div>
        <div class="stat"><span class="muted">Databases</span><strong>{{ $capacity['databases'] }}</strong></div>
        <div class="stat"><span class="muted">PHP-FPM processes (max)</span><strong>{{ $capacity['php_fpm']['children_total'] }}</strong><span class="muted">{{ $capacity['php_fpm']['children_per_pool'] }} per application, {{ number_format($capacity['php_fpm']['memory_limit_bytes'] / 1073741824, 0) }} GiB cap</span></div>
        <div class="stat"><span class="muted">Memory available</span><strong>{{ number_format($capacity['memory']['available_bytes'] / 1073741824, 1) }} GiB</strong><span class="muted">of {{ number_format($capacity['memory']['total_bytes'] / 1073741824, 1) }} GiB</span></div>
        <div class="stat"><span class="muted">Swap used</span><strong>{{ number_format(($capacity['swap']['total_bytes'] - $capacity['swap']['free_bytes']) / 1073741824, 1) }} GiB</strong><span class="muted">of {{ number_format($capacity['swap']['total_bytes'] / 1073741824, 1) }} GiB</span></div>
        <div class="stat"><span class="muted">Disk free</span><strong>{{ number_format($capacity['disk']['free_bytes'] / 1073741824, 0) }} GiB</strong><span class="muted">of {{ number_format($capacity['disk']['total_bytes'] / 1073741824, 0) }} GiB</span></div>
        <div class="stat"><span class="muted">Load (1 min)</span><strong>{{ number_format($capacity['load1'], 2) }}</strong><span class="muted">{{ $capacity['cpus'] }} CPU(s)</span></div>
    </div>
</section>
@endif

@if ($findings !== null)
<section class="card @if (count($findings) > 0) danger @endif">
    <h2>Conflict scan</h2>
    @if (count($findings) === 0)
        <p class="good">No hostname conflict; the CloudOps include is in place.</p>
    @else
        @foreach ($findings as $f)
            <p class="bad">{{ $f }}</p>
        @endforeach
    @endif
</section>
@endif

<section class="card">
    <h2>Applications <a class="button small" href="{{ route('applications.create') }}">New application</a></h2>
    @include('applications._table', ['applications' => $applications])
</section>

<section class="card">
    <h2>Recent deployments</h2>
    @include('deployments._table', ['deployments' => $deployments, 'withApplication' => true])
</section>
@endsection
