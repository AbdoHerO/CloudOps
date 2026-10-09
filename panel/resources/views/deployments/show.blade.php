@extends('layouts.app', $running ? ['refresh' => 5] : [])
@section('title', 'Deployment #'.$deployment->id)
@section('crumbs')
    <a href="{{ route('applications.index') }}" class="soft hover:text-ink">Websites</a> <span class="muted">/</span>
    <a href="{{ route('deployments.index', $deployment->application) }}" class="soft hover:text-ink">{{ $deployment->application->label() }}</a> <span class="muted">/</span>
    <span class="text-ink">Deployment #{{ $deployment->id }}</span>
@endsection
@section('content')
@php
    $how = ['manual' => 'started manually', 'webhook' => 'started by a Git push', 'revert' => 'rollback'][$deployment->trigger] ?? $deployment->trigger;
@endphp
<x-page-head :title="'Deployment #'.$deployment->id" :subtitle="$deployment->application->label().' · '.$how.' by '.$deployment->actorLabel()">
    <x-status :value="$deployment->status" />
</x-page-head>

@if ($running)
    <x-alert tone="info" title="Deployment in progress.">This page refreshes every 5 seconds until it ends. You can leave it: the deployment continues on the server.</x-alert>
@elseif ($deployment->status === 'rolled_back')
    <x-alert tone="warn" title="The new version failed after going live, so the previous release was put back automatically.">Your website kept working. The steps below show what failed.</x-alert>
@elseif ($deployment->status === 'failed')
    <x-alert tone="bad" title="The new version never went live.">Your website kept running the previous version. The steps below show what failed.</x-alert>
@elseif ($deployment->status === 'successful')
    <x-alert tone="ok" title="Deployed.">The new version is online.</x-alert>
@endif

<div class="section grid gap-5 lg:grid-cols-3">
    <div class="card lg:col-span-2">
        <div class="card-head"><h2>Steps</h2>@if ($deployment->duration())<span class="text-xs muted">{{ $deployment->duration() }}</span>@endif</div>
        @if ($deployment->steps)
            <div class="card-pad steps">
                @foreach ($deployment->steps as $step)
                    @php $state = ['ok' => 'step-ok', 'failed' => 'step-bad', 'running' => 'step-run'][$step['status']] ?? ''; @endphp
                    <div class="step {{ $state }}">
                        <span class="step-dot">
                            @if ($step['status'] === 'ok')<x-icon name="check" :size="13" />
                            @elseif ($step['status'] === 'failed')<x-icon name="x" :size="13" />
                            @elseif ($step['status'] === 'skipped')<x-icon name="chevron-right" :size="13" />
                            @else<span class="spinner"></span>@endif
                        </span>
                        <div class="min-w-0">
                            <div @class(['font-medium', 'muted' => $step['status'] === 'skipped'])>{{ \App\Models\Deployment::stepLabel($step['name']) }}</div>
                            @if (! empty($step['detail']))<div class="truncate text-xs muted" title="{{ $step['detail'] }}">{{ $step['detail'] }}</div>@endif
                        </div>
                        <span class="text-xs muted">{{ $step['status'] === 'skipped' ? 'skipped' : number_format($step['duration_ms'] / 1000, 1).' s' }}</span>
                    </div>
                @endforeach
            </div>
        @else
            <div class="card-pad soft">{{ $running ? 'Waiting for the first step…' : 'No step recorded.' }}</div>
        @endif
        @if ($deployment->error_step)
            <div class="card-foot justify-start gap-2"><x-icon name="circle-x" :size="16" class="text-bad" /> <span><strong>{{ \App\Models\Deployment::stepLabel($deployment->error_step) }}</strong> failed: <span class="soft">{{ $deployment->error_message }}</span></span></div>
        @endif
    </div>
    <div class="card">
        <div class="card-head"><h2>Details</h2></div>
        <dl class="kv card-pad text-[13px]">
            <dt>Branch</dt><dd class="mono">{{ $deployment->ref }}</dd>
            <dt>Commit</dt><dd class="mono">{{ $deployment->commit ? substr($deployment->commit, 0, 12) : '—' }}</dd>
            <dt>Release</dt><dd class="mono">{{ $deployment->release ?? '—' }}</dd>
            <dt>Started</dt><dd>{{ $deployment->started_at?->format('Y-m-d H:i:s') ?? 'queued' }}</dd>
            <dt>Finished</dt><dd>{{ $deployment->finished_at?->format('Y-m-d H:i:s') ?? '—' }}</dd>
            <dt>Database update</dt><dd>{{ $deployment->migrate ? 'yes' : 'no' }}</dd>
        </dl>
    </div>
</div>

<div class="section card">
    <div class="card-head"><h2>Technical log</h2><span class="text-xs muted">secret values from the .env are masked</span></div>
    <div class="card-pad">
        @if ($agentError)
            <x-alert tone="bad">The log could not be read: {{ $agentError }}</x-alert>
        @elseif (count($log) === 0)
            <p class="soft">No log yet.</p>
        @else
            <pre class="log">{{ implode("\n", $log) }}</pre>
        @endif
    </div>
</div>
@endsection
