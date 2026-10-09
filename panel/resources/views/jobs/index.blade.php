@extends('layouts.app')
@section('title', 'Activity')
@section('content')
<x-page-head title="Activity" subtitle="What the server is doing and has done: deployments, backups, certificates and file operations.">
    @if ($running > 0)<x-badge tone="brand" live>{{ $running }} running</x-badge>@endif
</x-page-head>

<nav class="segmented mb-4" aria-label="Activity">
    <a href="{{ route('jobs.index') }}" aria-current="page"><x-icon name="workflow" :size="14" /> Operations</a>
    <a href="{{ route('audit.index') }}"><x-icon name="list-checks" :size="14" /> Audit log</a>
</nav>

<div class="card">
    @if ($items->isEmpty())
        <x-empty icon="activity" title="Nothing yet">Deployments, backups, certificates and file operations appear here as they run.</x-empty>
    @else
        <div class="divide">
            @foreach ($items as $item)
                @php
                    $icon = ['job' => 'workflow', 'deployment' => 'rocket', 'backup' => 'archive'][$item['kind']];
                    $who = str_starts_with($item['by'], 'user:') ? 'you' : (str_starts_with($item['by'], 'webhook:') ? 'Git push' : ($item['by'] === 'scheduler' ? 'schedule' : $item['by']));
                @endphp
                <a href="{{ $item['url'] }}" class="flex items-center gap-4 px-[22px] py-3.5 text-ink hover:bg-surface-2">
                    <span class="grid h-9 w-9 flex-none place-items-center rounded-[10px] bg-surface-3 text-ink-2"><x-icon :name="$icon" :size="17" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="flex flex-wrap items-center gap-x-2"><span class="font-medium">{{ $item['title'] }}</span> <span class="truncate text-[13px] soft">{{ $item['resource'] }}</span></span>
                        @if ($item['stage'])<span class="block truncate text-xs muted">{{ $item['stage'] }}</span>@endif
                    </span>
                    <span class="hidden flex-none text-right text-xs muted sm:block">{{ $item['at']?->diffForHumans() }}<br>by {{ $who }}</span>
                    <span class="flex-none"><x-status :value="$item['status']" /></span>
                </a>
            @endforeach
        </div>
    @endif
</div>
@endsection
