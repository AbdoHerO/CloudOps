@extends('layouts.app')
@section('title', 'Audit log')
@section('content')
<x-page-head title="Activity" subtitle="Who did what, on which website, and when. Values and passwords are never recorded." />

<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <nav class="segmented" aria-label="Activity">
        <a href="{{ route('jobs.index') }}"><x-icon name="workflow" :size="14" /> Operations</a>
        <a href="{{ route('audit.index') }}" aria-current="page"><x-icon name="list-checks" :size="14" /> Audit log</a>
    </nav>
    <form method="GET" action="{{ route('audit.index') }}" class="flex flex-wrap items-center gap-2" role="search">
        <label class="sr-only" for="audit-website">Website</label>
        <select class="select w-44" id="audit-website" name="website">
            <option value="">All websites</option>
            @foreach ($websites as $w)<option value="{{ $w }}" @selected($website === $w)>{{ $w }}</option>@endforeach
        </select>
        <label class="sr-only" for="audit-kind">Kind</label>
        <select class="select w-40" id="audit-kind" name="kind">
            <option value="">Everything</option>
            @foreach (\App\Models\ActivityEntry::KINDS as $key => $label)<option value="{{ $key }}" @selected($kind === $key)>{{ $label }}</option>@endforeach
        </select>
        <label class="sr-only" for="audit-q">Search</label>
        <input class="input w-48" id="audit-q" type="search" name="q" value="{{ $q }}" placeholder="Search…" maxlength="100">
        <button type="submit" class="btn btn-secondary">Filter</button>
        @if ($website !== '' || $kind !== '' || $q !== '')<a href="{{ route('audit.index') }}" class="btn btn-ghost">Clear</a>@endif
    </form>
</div>

<div class="card">
    @if ($entries->isEmpty())
        <x-empty icon="list-checks" title="Nothing recorded {{ $website !== '' || $kind !== '' || $q !== '' ? 'for this filter' : 'yet' }}">Actions on websites, files, settings, domains, backups and sign-ins appear here.</x-empty>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th class="hidden md:table-cell">When</th><th class="hidden md:table-cell">Who</th><th class="hidden md:table-cell">Website</th><th>What</th><th class="hidden lg:table-cell">From</th></tr></thead>
                <tbody>
                @foreach ($entries as $e)
                    <tr>
                        <td class="hidden whitespace-nowrap soft md:table-cell" title="{{ $e->created_at?->format('Y-m-d H:i:s') }} UTC">{{ $e->created_at?->diffForHumans() }}</td>
                        <td class="hidden whitespace-nowrap md:table-cell">{{ $e->who() }}</td>
                        <td class="hidden whitespace-nowrap md:table-cell">
                            @if ($e->website)
                                <a href="{{ route('audit.index', ['website' => $e->website]) }}" class="mono text-[13px]">{{ $e->website }}</a>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td>
                            <div class="flex flex-wrap items-start gap-x-2 gap-y-1">
                                @if ($e->outcome !== 'ok')<x-badge tone="bad">Failed</x-badge>@endif
                                <span>{{ $e->summary }}</span>
                            </div>
                            <div class="mono text-[11.5px] muted">{{ $e->action }}</div>
                            <div class="mt-1 text-xs soft md:hidden">{{ $e->created_at?->diffForHumans() }} · {{ $e->who() }}@if ($e->website) · <a href="{{ route('audit.index', ['website' => $e->website]) }}" class="mono">{{ $e->website }}</a>@endif</div>
                        </td>
                        <td class="hidden whitespace-nowrap text-xs muted lg:table-cell">{{ $e->ip ?? 'server' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if ($entries->hasPages())
            <div class="card-foot">
                <span class="text-xs muted">{{ $entries->total() }} entries · page {{ $entries->currentPage() }} of {{ $entries->lastPage() }}</span>
                <div class="flex gap-2">
                    @if (! $entries->onFirstPage())<a class="btn btn-secondary btn-sm" href="{{ $entries->previousPageUrl() }}">Newer</a>@endif
                    @if ($entries->hasMorePages())<a class="btn btn-secondary btn-sm" href="{{ $entries->nextPageUrl() }}">Older</a>@endif
                </div>
            </div>
        @endif
    @endif
</div>
<p class="mt-3 text-xs muted">Kept for a year. The agent keeps its own technical record of every operation on the server (<span class="mono">/var/log/cloudops/agent-audit.log</span>).</p>
@endsection
