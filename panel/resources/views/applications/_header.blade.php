{{-- The website workspace: identity, status, the main actions and the section tabs. $tab names
     the section shown; $record (the agent's record) is optional. --}}
@php
    $primary = $application->primaryHostname();
    $secure = $primary !== null && (isset(($record ?? [])['tls'][$primary]) || isset(($tls ?? [])[$primary]));
    // A viewer sees the sections that show no file, setting or log (ApplicationPolicy).
    $operate = auth()->user()->can('operate', $application);
    $tabs = array_filter([
        'overview' => ['Overview', 'house', route('applications.show', $application)],
        'deployments' => ['Deployments', 'rocket', route('deployments.index', $application)],
        'files' => $operate ? ['Files', 'folder-open', route('files.index', $application)] : null,
        'domains' => ['Domains', 'globe', route('domains.index', $application)],
        'environment' => $operate ? ['Environment', 'key-round', route('environment.edit', $application)] : null,
        'database' => $operate && ! $application->isStatic() ? ['Database', 'database', route('databases.show', $application)] : null,
        'workers' => $application->type === 'laravel' ? ['Workers', 'cpu', route('workers.show', $application)] : null,
        'logs' => $operate ? ['Logs', 'scroll-text', route('logs.show', $application)] : null,
        'backups' => ['Backups', 'archive', route('backups.index', $application)],
        'settings' => $operate ? ['Settings', 'settings', route('settings.edit', $application)] : null,
    ]);
@endphp
@section('crumbs')
    <a href="{{ route('applications.index') }}" class="soft hover:text-ink">Websites</a> <span class="muted">/</span> <span class="text-ink">{{ $application->label() }}</span>
@endsection
<div class="page-head">
    <div class="flex min-w-0 items-center gap-4">
        <span class="grid h-12 w-12 flex-none place-items-center rounded-[13px] bg-brand-soft text-lg font-semibold text-brand">{{ strtoupper(mb_substr($application->label(), 0, 1)) }}</span>
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 class="page-title truncate">{{ $application->label() }}</h1>
                <x-status :value="$application->status" />
            </div>
            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] soft">
                @if ($primary)
                    <a href="{{ ($secure ? 'https' : 'http') }}://{{ $primary }}/" rel="noreferrer" target="_blank" class="inline-flex items-center gap-1">
                        <x-icon :name="$secure ? 'lock' : 'globe'" :size="13" />{{ $primary }}<x-icon name="arrow-up-right" :size="13" />
                    </a>
                @endif
                <span>{{ $application->runsPhp() ? ($application->type === 'laravel' ? 'Laravel · ' : '').'PHP '.$application->php_version : ($application->isNextJs() ? 'Next.js · Node.js' : ($application->hasRuntime() ? 'Node.js app' : 'Static site')) }}</span>
                @if ($application->name)<span class="mono text-xs muted">{{ $application->slug }}</span>@endif
            </div>
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @if ($primary && $application->status === 'deployed')
            <a class="btn btn-secondary" href="{{ ($secure ? 'https' : 'http') }}://{{ $primary }}/" rel="noreferrer" target="_blank"><x-icon name="external-link" :size="16" /> Visit</a>
        @endif
        @if ($operate)
            <form method="POST" action="{{ route('deployments.store', $application) }}">
                @csrf
                <button type="submit" class="btn btn-primary" data-loading="Starting…"><x-icon name="rocket" :size="16" /> Deploy now</button>
            </form>
        @else
            <x-badge>View only</x-badge>
        @endif
    </div>
</div>
<nav class="tabs" aria-label="Website sections">
    @foreach ($tabs as $key => [$label, $icon, $url])
        <a class="tab" href="{{ $url }}" @if ($tab === $key) aria-current="page" @endif><x-icon :name="$icon" :size="16" /> {{ $label }}</a>
    @endforeach
</nav>
@if (! empty($agentError))
    <x-alert tone="bad" class="mb-5" title="The server agent did not answer.">Some details are missing on this page. {{ $agentError }}</x-alert>
@endif
