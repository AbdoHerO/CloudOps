@extends('layouts.app')
@section('title', $application->label().' workers')
@section('content')
@include('applications._header')

@php
    $running = $workers['workers'] ?? [];
    $schedulerOn = (bool) ($workers['scheduler'] ?? false);
@endphp

<div class="grid gap-5 lg:grid-cols-3">
    <div class="card lg:col-span-2">
        <div class="card-head">
            <div>
                <h2>Background workers</h2>
                <p class="mt-1 text-[13px] soft">Workers process the website's queued jobs (emails, imports, notifications) in the background. They restart after every deployment and finish their current job first.</p>
            </div>
            <x-badge :tone="count($running) > 0 ? 'ok' : 'plain'">{{ count($running) }} running</x-badge>
        </div>
        @if ($application->initial_workers)
            <div class="card-pad pb-0"><x-alert tone="info">{{ $application->initial_workers }} worker(s) were chosen when the website was created: they start after the first successful deployment.</x-alert></div>
        @endif
        @if (count($running) > 0)
            <div class="divide">
                @foreach ($running as $w)
                    <div class="flex items-center justify-between gap-3 px-[22px] py-3">
                        <span class="inline-flex items-center gap-2.5"><x-icon name="cpu" :size="16" class="muted" /><span class="mono text-[13px]">{{ $w['unit'] }}</span></span>
                        <x-badge :tone="$w['active'] === 'active' ? 'ok' : 'bad'">{{ $w['active'] === 'active' ? 'Running' : ucfirst($w['active']) }}</x-badge>
                    </div>
                @endforeach
            </div>
        @else
            <x-empty icon="cpu" title="No worker running">Choose how many workers to run with the form on the right. A website without queued jobs does not need any.</x-empty>
        @endif
        @if (count($running) > 0)
            @can('operate', $application)
            <form method="POST" action="{{ route('workers.restart', $application) }}" class="card-foot">
                @csrf
                <span class="text-xs muted">Restart them after changing settings by hand. Each one finishes its current job first.</span>
                <button type="submit" class="btn btn-secondary btn-sm" data-loading="Restarting…"><x-icon name="refresh-cw" :size="14" /> Restart workers</button>
            </form>
            @endcan
        @endif
    </div>

    <div class="grid content-start gap-5">
        <div class="card">
            <div class="card-head"><h2>Worker settings</h2></div>
            @can('operate', $application)
            <form method="POST" action="{{ route('workers.apply', $application) }}" class="card-pad grid gap-4">
                @csrf
                <div class="field">
                    <label class="label" for="count">Number of workers</label>
                    <select class="select" id="count" name="count">
                        @foreach (range(0, 4) as $n)
                            <option value="{{ $n }}" @selected(count($running) === $n)>{{ $n === 0 ? 'None' : $n }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label class="label" for="queues">Queues</label>
                    <input class="input mono" id="queues" name="queues" value="{{ implode(',', $queues) }}" placeholder="default" maxlength="200">
                    <span class="help">Comma-separated, in priority order. Leave <span class="mono">default</span> if unsure.</span>
                </div>
                <button type="submit" class="btn btn-primary" data-loading="Applying…">Apply</button>
            </form>
            @endcan
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <h2>Scheduler</h2>
                    <p class="mt-1 text-[13px] soft">Runs the website's scheduled tasks every minute.</p>
                </div>
                <x-badge :tone="$schedulerOn ? 'ok' : 'plain'">{{ $schedulerOn ? 'On' : 'Off' }}</x-badge>
            </div>
            @if ($application->initial_scheduler)
                <div class="card-pad pb-0"><x-alert tone="info">Chosen when the website was created: it is turned on after the first successful deployment.</x-alert></div>
            @endif
            @can('operate', $application)
            <form method="POST" action="{{ route('workers.scheduler', $application) }}" class="card-pad">
                @csrf
                <input type="hidden" name="enabled" value="{{ $schedulerOn ? '0' : '1' }}">
                <button type="submit" @class(['btn w-full', 'btn-secondary' => $schedulerOn, 'btn-primary' => ! $schedulerOn]) data-loading="Saving…">
                    <x-icon :name="$schedulerOn ? 'pause' : 'play'" :size="15" /> {{ $schedulerOn ? 'Turn off' : 'Turn on' }}
                </button>
            </form>
            @endcan
        </div>
    </div>
</div>

<details class="section card">
    <summary class="card-head cursor-pointer list-none"><h2>Technical details</h2><span class="flex items-center gap-2 text-xs muted">for advanced users <x-icon name="chevron-down" :size="15" /></span></summary>
    <dl class="kv card-pad">
        <dt>Workers</dt><dd><span class="mono">artisan queue:work</span> as <span class="mono">co-{{ $application->slug }}</span>, systemd units <span class="mono">cloudops-{{ $application->slug }}-worker@N</span></dd>
        <dt>Scheduler</dt><dd><span class="mono">artisan schedule:run</span> every minute from <span class="mono">/etc/cron.d/cloudops-{{ $application->slug }}</span></dd>
        <dt>Release</dt><dd class="soft">both run from the live version and need a deployed website</dd>
    </dl>
</details>
@endsection
