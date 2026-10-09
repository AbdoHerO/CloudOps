@extends('layouts.app')
@section('title', 'Overview')
@section('crumbs', 'Overview')
@section('content')
@php
    $gib = fn ($b) => number_format(((int) $b) / 1073741824, 1);
    $pct = fn ($used, $total) => $total > 0 ? (int) round($used * 100 / $total) : 0;
    $online = $applications->where('status', 'deployed')->count();
    $unhealthy = $applications->filter(fn ($a) => ($h = $a->healthChecks->first()) && ! $h->healthy);
    $attention = collect($capacity['warnings'] ?? [])
        ->merge($unhealthy->map(fn ($a) => $a->label().' is not answering correctly: '.$a->healthChecks->first()->detail))
        ->merge($findings ?? [])
        ->merge($storageNotes ?? [])
        ->merge(collect($host['checks'] ?? [])->filter(fn ($c) => $c['required'] && $c['status'] !== 'ok')->map(fn ($c) => "Server check {$c['name']}: {$c['detail']}"));
    $certs = collect($tls['certificates'] ?? []);
@endphp
<x-page-head title="Overview" :subtitle="$host ? 'Your hosting server is '.($host['ready'] ? 'ready' : 'not ready').' · Agent '.$host['agent_version'].' · '.ucfirst($host['os']['id']).' '.$host['os']['version_id'] : (auth()->user()->is_admin ? 'Your hosting server at a glance' : 'Your websites at a glance')">
    @can('create-website')<a class="btn btn-primary" href="{{ route('applications.create') }}"><x-icon name="plus" :size="16" /> New website</a>@endcan
</x-page-head>

@if ($agentError)
    <x-alert tone="bad" title="The server agent is not reachable.">Hosting actions are unavailable until it answers again. Details: {{ $agentError }}</x-alert>
@endif

<div class="stats {{ $agentError ? 'mt-5' : '' }}">
    <div class="stat">
        <div class="stat-label"><x-icon name="layers" :size="15" /> Websites</div>
        <div class="stat-value">{{ $applications->count() }}</div>
        <div class="stat-note">{{ $online }} online{{ $capacity ? ' · limit '.$capacity['applications']['limit'] : '' }}</div>
    </div>
    @if ($tls)
    <div class="stat">
        <div class="stat-label"><x-icon name="shield-check" :size="15" /> Domains &amp; SSL</div>
        <div class="stat-value">{{ count($tls['zones'] ?? []) }}</div>
        <div class="stat-note">
            @if ($certs->isEmpty()) no certificate yet
            @else {{ $certs->where('status', 'valid')->count() }} of {{ $certs->count() }} certificate(s) valid
            @endif
        </div>
    </div>
    @endif
    @if ($capacity)
        @php $memUsed = $capacity['memory']['total_bytes'] - $capacity['memory']['available_bytes']; $m = $pct($memUsed, $capacity['memory']['total_bytes']); @endphp
        <div class="stat">
            <div class="stat-label"><x-icon name="memory-stick" :size="15" /> Memory in use</div>
            <div class="stat-value">{{ $m }}%</div>
            <div class="stat-note">{{ $gib($capacity['memory']['available_bytes']) }} GiB free of {{ $gib($capacity['memory']['total_bytes']) }} GiB</div>
            <progress @class(['meter', 'meter-warn' => $m >= 80, 'meter-bad' => $m >= 92]) value="{{ min(100, $m) }}" max="100"></progress>
        </div>
        @php $diskUsed = $capacity['disk']['total_bytes'] - $capacity['disk']['free_bytes']; $d = $pct($diskUsed, $capacity['disk']['total_bytes']); @endphp
        <div class="stat">
            <div class="stat-label"><x-icon name="hard-drive" :size="15" /> Disk in use</div>
            <div class="stat-value">{{ $d }}%</div>
            <div class="stat-note">{{ number_format($capacity['disk']['free_bytes'] / 1073741824, 0) }} GiB free of {{ number_format($capacity['disk']['total_bytes'] / 1073741824, 0) }} GiB</div>
            <progress @class(['meter', 'meter-warn' => $d >= 80, 'meter-bad' => $d >= 92]) value="{{ min(100, $d) }}" max="100"></progress>
        </div>
    @endif
</div>

<div class="section grid gap-5 lg:grid-cols-3">
    <div class="card lg:col-span-2">
        <div class="card-head">
            <h2>Websites</h2>
            <a class="btn btn-ghost btn-sm" href="{{ route('applications.index') }}">View all <x-icon name="arrow-right" :size="14" /></a>
        </div>
        @include('applications._list', ['applications' => $applications->take(6)])
    </div>

    <div class="grid content-start gap-5">
        <div class="card">
            <div class="card-head"><h2>Needs attention</h2>@if ($attention->isNotEmpty())<x-badge tone="warn">{{ $attention->count() }}</x-badge>@endif</div>
            <div class="card-pad">
                @if ($attention->isEmpty())
                    <div class="flex items-center gap-3 text-[13.5px] soft"><span class="grid h-8 w-8 place-items-center rounded-full bg-[var(--ok-soft)] text-ok"><x-icon name="circle-check" :size="17" /></span> All clear. Nothing needs your attention.</div>
                @else
                    <ul class="grid gap-3">
                        @foreach ($attention as $line)
                            <li class="flex gap-2.5 text-[13.5px]"><x-icon name="triangle-alert" :size="16" class="mt-0.5 flex-none text-warn" /> <span class="soft">{{ $line }}</span></li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>

        @if ($capacity)
            <div class="card">
                <div class="card-head"><h2>Server resources</h2><span class="text-xs muted">load {{ number_format($capacity['load1'], 2) }} · {{ $capacity['cpus'] }} CPU</span></div>
                <div class="card-pad grid gap-4">
                    @foreach ([
                        ['Websites', $capacity['applications']['count'], $capacity['applications']['limit'], ''],
                        ['Queue workers', $capacity['workers']['count'], $capacity['workers']['limit'], ''],
                        ['PHP processes at full load', $capacity['php_fpm']['children_total'], max(1, intdiv((int) $capacity['php_fpm']['memory_limit_bytes'], 64 << 20)), ''],
                        ['Swap used', $gib($capacity['swap']['total_bytes'] - $capacity['swap']['free_bytes']), $gib($capacity['swap']['total_bytes']), ' GiB'],
                    ] as [$label, $used, $limit, $unit])
                        @php $p = $pct((float) $used, (float) $limit); @endphp
                        <div>
                            <div class="flex justify-between text-[13px]"><span class="soft">{{ $label }}</span><span class="font-medium">{{ $used }} / {{ $limit }}{{ $unit }}</span></div>
                            <progress @class(['meter', 'meter-warn' => $p >= 80, 'meter-bad' => $p >= 95]) value="{{ min(100, $p) }}" max="100"></progress>
                        </div>
                    @endforeach
                    <div class="text-xs muted">{{ $capacity['databases'] }} database(s)</div>
                </div>
            </div>
        @endif
    </div>
</div>

<div class="section card">
    <div class="card-head"><h2>Recent deployments</h2></div>
    @include('deployments._table', ['deployments' => $deployments, 'withApplication' => true, 'compact' => true])
</div>

@if ($host)
    <details class="section card">
        <summary class="card-head cursor-pointer list-none"><h2>Server details</h2><span class="flex items-center gap-2 text-xs muted">{{ count($host['checks']) }} checks <x-icon name="chevron-down" :size="15" /></span></summary>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Check</th><th>Status</th><th>Detail</th></tr></thead>
                <tbody>
                @foreach ($host['checks'] as $check)
                    <tr>
                        <td class="font-medium">{{ $check['name'] }}@if (! $check['required']) <span class="muted text-xs">(info)</span>@endif</td>
                        <td><x-badge :tone="$check['status'] === 'ok' ? 'ok' : ($check['required'] ? 'bad' : 'plain')">{{ $check['status'] }}</x-badge></td>
                        <td class="soft">{{ $check['detail'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </details>
@endif
@endsection
