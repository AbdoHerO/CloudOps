<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <meta name="color-scheme" content="light dark">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'CloudOps') · CloudOps</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body @isset($refresh) data-autoreload="{{ $refresh }}" @endisset>
@if (auth()->check() && ! $__env->hasSection('bare'))
@php
    $nav = [
        ['Dashboard', 'layout-dashboard', route('dashboard'), request()->routeIs('dashboard')],
        ['Websites', 'layers', route('applications.index'), request()->routeIs('applications.*', 'deployments.*', 'domains.index', 'environment.*', 'databases.*', 'workers.*', 'logs.*', 'backups.*', 'settings.*', 'files.*')],
        ['Domains & SSL', 'shield-check', route('managed.index'), request()->routeIs('managed.*', 'https.*')],
        ['Activity', 'activity', route('jobs.index'), request()->routeIs('jobs.*', 'audit.*')],
    ];
    if (auth()->user()->is_admin) {
        $nav[] = ['Accounts', 'users', route('accounts.index'), request()->routeIs('accounts.*')];
        $nav[] = ['Settings', 'settings', route('storage.show'), request()->routeIs('storage.*', 'kept.*', 'mcp.*')];
    }
    $busy = \App\Http\Controllers\JobController::running();
@endphp
<div class="shell" data-shell>
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="{{ route('dashboard') }}">
            <span class="brand-mark"><x-icon name="cloud" :size="17" /></span>
            CloudOps
        </a>
        @can('create-website')<a class="btn btn-primary mb-2 w-full" href="{{ route('applications.create') }}"><x-icon name="plus" :size="16" /> New website</a>@endcan
        <div class="nav-label">Hosting</div>
        <nav class="grid gap-1" aria-label="Main">
            @foreach ($nav as [$label, $icon, $url, $on])
                <a class="nav-link" href="{{ $url }}" @if ($on) aria-current="page" @endif><x-icon :name="$icon" /> {{ $label }}</a>
            @endforeach
        </nav>
        <div class="sidebar-foot">
            <a class="nav-link mb-3" href="{{ route('guide.show') }}" @if (request()->routeIs('guide.*')) aria-current="page" @endif><x-icon name="circle-play" /> Video guide</a>
            <div class="flex items-center gap-3 px-2">
                <span class="grid h-8 w-8 flex-none place-items-center rounded-full bg-brand-soft text-xs font-semibold text-brand">{{ strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                <div class="min-w-0 flex-1">
                    <div class="truncate text-[13px] font-medium">{{ auth()->user()->name }}</div>
                    <div class="truncate text-xs muted">{{ auth()->user()->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" title="Sign out" aria-label="Sign out"><x-icon name="log-out" :size="16" /></button>
                </form>
            </div>
        </div>
    </aside>
    <div class="main">
        <header class="topbar">
            <button type="button" class="btn btn-ghost btn-icon menu-toggle" data-nav-toggle aria-controls="sidebar" aria-expanded="false" aria-label="Menu"><x-icon name="menu" /></button>
            <div class="min-w-0 flex-1 truncate text-[13px] soft">@yield('crumbs')</div>
            @yield('topbar-actions')
            <a href="{{ route('jobs.index') }}" class="badge badge-brand badge-live" data-busy data-busy-url="{{ route('jobs.active') }}" @if ($busy === 0) hidden @endif><span data-busy-count>{{ $busy }}</span>&nbsp;running</a>
        </header>
        <main class="content">
            @if (session('status'))
                <x-alert tone="ok" class="mb-5" data-dismiss-after="7">{{ session('status') }}</x-alert>
            @endif
            @if ($errors->any())
                <x-alert tone="bad" class="mb-5">
                    @foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach
                </x-alert>
            @endif
            @yield('content')
        </main>
    </div>
</div>
@else
<main class="auth">
    <div class="w-full max-w-[440px]">
        <div class="brand mb-4 justify-center">
            <span class="brand-mark"><x-icon name="cloud" :size="17" /></span>
            CloudOps
        </div>
        @if (session('status'))<x-alert tone="ok" class="mb-4">{{ session('status') }}</x-alert>@endif
        @if ($errors->any())
            <x-alert tone="bad" class="mb-4">@foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach</x-alert>
        @endif
        @yield('content')
    </div>
</main>
@endif

<dialog class="modal" data-confirm-dialog aria-labelledby="confirm-title">
    <form method="dialog">
        <div class="modal-body">
            <h3 id="confirm-title" data-confirm-title>Are you sure?</h3>
            <p class="mt-2 soft" data-confirm-text></p>
            <div class="field mt-4" data-confirm-typed hidden>
                <label class="label" for="confirm-typed-input">Type <span class="mono" data-confirm-expected></span> to confirm</label>
                <input class="input" id="confirm-typed-input" autocomplete="off" data-confirm-input>
            </div>
        </div>
        <div class="modal-foot">
            <button value="cancel" class="btn btn-secondary">Cancel</button>
            <button value="ok" class="btn btn-primary" data-confirm-ok>Confirm</button>
        </div>
    </form>
</dialog>
</body>
</html>
