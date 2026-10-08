{{-- Title and tabs of an application's pages. $tab names the page shown. --}}
<h1>{{ $application->label() }}
    @if ($application->name)<span class="muted mono">{{ $application->slug }}</span>@endif
    <span class="muted">{{ $application->type === 'laravel' ? 'Laravel' : 'PHP' }} · PHP {{ $application->php_version }}</span>
    <span @class(['pill', 'good' => $application->status === 'deployed', 'wait' => $application->status !== 'deployed'])>{{ $application->status === 'deployed' ? 'deployed' : 'not deployed yet' }}</span>
</h1>
@php
    $tabs = array_filter([
        'overview' => ['Overview', route('applications.show', $application)],
        'deployments' => ['Deployments', route('deployments.index', $application)],
        'domains' => ['Domains', route('domains.index', $application)],
        'environment' => ['Environment', route('environment.edit', $application)],
        'database' => ['Database', route('databases.show', $application)],
        'workers' => $application->type === 'laravel' ? ['Workers', route('workers.show', $application)] : null,
        'logs' => ['Logs', route('logs.show', $application)],
        'backups' => ['Backups', route('backups.index', $application)],
        'settings' => ['Settings', route('settings.edit', $application)],
    ]);
@endphp
<nav class="tabs">
    @foreach ($tabs as $key => $link)
        <a href="{{ $link[1] }}" @class(['on' => $tab === $key])>{{ $link[0] }}</a>
    @endforeach
</nav>
@if (! empty($agentError))
    <p class="bad">The agent did not answer: {{ $agentError }}</p>
@endif
