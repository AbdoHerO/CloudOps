@extends('layouts.app')
@section('title', $job->label())
@section('crumbs')
    <a href="{{ route('jobs.index') }}" class="soft hover:text-ink">Activity</a> <span class="muted">/</span> <span class="text-ink">{{ $job->label() }}</span>
@endsection
@section('content')
@php
    $managed = $job->type === 'domain.secure' ? \App\Models\Domain::query()->where('name', $job->resource)->first() : null;
    $back = match (true) {
        $managed !== null => [route('managed.show', $managed), 'Back to '.$managed->name],
        in_array($job->type, ['domain.secure', 'certificates.renew'], true) => [route('managed.index'), 'Back to Domains & SSL'],
        $job->application !== null && str_starts_with($job->type, 'certificate') => [route('domains.index', $job->application), 'Back to the domains of '.$job->application->label()],
        $job->application !== null && str_starts_with($job->type, 'file.') => [route('files.index', ['application' => $job->application, 'area' => $job->params['area'] ?? null, 'path' => $job->params['dir'] ?? null]), 'Back to the files'],
        $job->application !== null => [route('applications.show', $job->application), 'Back to '.$job->application->label()],
        default => [route('jobs.index'), 'All activity'],
    };
@endphp

<x-page-head :title="$job->label()" :subtitle="$job->resource">
    <span data-job-badge><x-status :value="$job->status" /></span>
</x-page-head>

<div class="mx-auto grid max-w-3xl gap-5" @unless ($job->isFinished()) data-job-status-url="{{ route('jobs.status', $job) }}" @endunless>
    <div class="card card-pad grid gap-4">
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
                <div class="text-xs font-medium uppercase tracking-wide muted">{{ $job->isFinished() ? 'Result' : 'Now' }}</div>
                <div class="mt-1 text-[15px] font-medium" data-job-stage>{{ $job->status === 'failed' ? $job->error : ($job->stage ?? 'Waiting to start') }}</div>
            </div>
            <div class="flex-none text-right text-xs muted">
                @if ($job->duration())<div>{{ $job->duration() }}</div>@endif
                <div>{{ $job->created_at?->diffForHumans() }}</div>
            </div>
        </div>
        @unless ($job->isFinished())
            <progress class="progress" max="100" @if ($job->progress !== null) value="{{ $job->progress }}" @endif data-job-progress aria-label="Progress"></progress>
            <p class="flex items-center gap-2 text-[13px] soft"><x-icon name="info" :size="15" /> You can leave this page: the server carries on, and the result stays here under Activity.</p>
        @endunless
    </div>

    @if ($job->status === 'successful')
        <x-alert tone="ok" title="Done.">{{ $job->stage }}</x-alert>
        @if (isset($job->result['deployment_id']))
            <div><a class="btn btn-primary" href="{{ route('deployments.show', $job->result['deployment_id']) }}"><x-icon name="rocket" :size="16" /> Follow the deployment</a></div>
        @endif
    @elseif ($job->status === 'failed')
        <x-alert tone="bad" title="It did not work.">Nothing was left half done: what worked before still works.</x-alert>
        @if ($job->error_detail && auth()->user()?->can('admin'))
            <details class="card">
                <summary class="card-head cursor-pointer list-none"><h2>Technical details</h2><x-icon name="chevron-down" :size="15" class="muted" /></summary>
                <pre class="code-block mono m-[22px] mt-4 text-[12.5px]">{{ $job->error_detail }}</pre>
            </details>
        @endif
    @elseif ($job->status === 'cancelled')
        <x-alert tone="info">Cancelled before it started: nothing was changed.</x-alert>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-3">
        <a class="btn btn-ghost" href="{{ $back[0] }}"><x-icon name="arrow-left" :size="16" /> {{ $back[1] }}</a>
        @if ($job->status === 'queued' && ($job->application === null || auth()->user()->can('operate', $job->application)))
            <form method="POST" action="{{ route('jobs.cancel', $job) }}">
                @csrf
                <button type="submit" class="btn btn-secondary">Cancel</button>
            </form>
        @endif
    </div>

    <details class="card">
        <summary class="card-head cursor-pointer list-none"><h2>Details</h2><x-icon name="chevron-down" :size="15" class="muted" /></summary>
        <dl class="kv card-pad">
            <dt>Operation</dt><dd class="mono text-[13px]">{{ $job->type }}</dd>
            <dt>Requested by</dt><dd>{{ str_starts_with($job->requested_by, 'user:') ? (\App\Models\User::query()->whereKey((int) substr($job->requested_by, 5))->value('name') ?? 'A former user') : $job->requested_by }}</dd>
            <dt>Queued</dt><dd>{{ $job->created_at?->format('Y-m-d H:i:s') }} UTC</dd>
            @if ($job->started_at)<dt>Started</dt><dd>{{ $job->started_at->format('Y-m-d H:i:s') }} UTC</dd>@endif
            @if ($job->finished_at)<dt>Finished</dt><dd>{{ $job->finished_at->format('Y-m-d H:i:s') }} UTC</dd>@endif
        </dl>
    </details>
</div>
@endsection
