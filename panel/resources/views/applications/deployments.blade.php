@extends('layouts.app')
@section('title', $application->label().' deployments')
@section('content')
@include('applications._header')

<div class="card">
    <div class="card-head">
        <div>
            <h2>Deploy a new version</h2>
            <p class="mt-1 text-[13px] soft">@if ($application->isUploaded())From the files in <a href="{{ route('files.index', ['application' => $application, 'area' => 'source']) }}">Website files</a>.@else From branch <span class="mono">{{ $application->repository_branch }}</span>.@endif It goes live only once it answers correctly; if it fails afterwards, the previous version comes back by itself.</p>
        </div>
    </div>
    @can('operate', $application)
    <form method="POST" action="{{ route('deployments.store', $application) }}" class="card-pad flex flex-wrap items-center gap-x-6 gap-y-3">
        @csrf
        <label class="check"><input type="checkbox" name="migrate" value="1"> <span>Update the database structure</span></label>
        <label class="check"><input type="checkbox" name="skip_assets" value="1"> <span>Skip the front-end build</span></label>
        <button type="submit" class="btn btn-primary ml-auto" data-loading="Starting…"><x-icon name="rocket" :size="16" /> Deploy now</button>
    </form>
    @endcan
</div>

<div class="section card">
    <div class="card-head"><h2>History</h2><span class="text-xs muted">{{ $deployments->count() }} shown</span></div>
    @include('deployments._table', ['deployments' => $deployments, 'retained' => $releases['releases'] ?? [], 'current' => $releases['current_release'] ?? null])
</div>

@if ($releases && count($releases['releases']) > 0)
<div class="section card">
    <div class="card-head">
        <div>
            <h2>Versions kept on the server</h2>
            <p class="mt-1 text-[13px] soft">The 5 newest versions are kept, ready to switch back to instantly. Nothing is rebuilt and the database is not changed.</p>
        </div>
    </div>
    <div class="divide">
        @foreach (array_reverse($releases['releases']) as $release)
            <div class="flex flex-wrap items-center justify-between gap-3 px-[22px] py-3">
                <div><span class="mono">{{ $release }}</span> <span class="ml-2 text-xs muted">{{ \App\Support\Release::time($release)?->diffForHumans() }}</span></div>
                @if ($release === $releases['current_release'])
                    <x-badge tone="ok">Live</x-badge>
                @else
                    @can('operate', $application)
                    <form method="POST" action="{{ route('deployments.revert', $application) }}" data-confirm="The website switches to version {{ $release }} immediately." data-confirm-title="Roll back to this version?" data-confirm-label="Roll back">
                        @csrf
                        <input type="hidden" name="release" value="{{ $release }}">
                        <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="rotate-ccw" :size="14" /> Roll back to this release</button>
                    </form>
                    @endcan
                @endif
            </div>
        @endforeach
    </div>
</div>
@endif
@endsection
