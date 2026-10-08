@extends('layouts.app')
@section('title', $application->label())
@section('content')
@include('applications._header')

@php
    $primary = $application->primaryHostname();
    $workerCount = (int) ($record['workers']['count'] ?? 0);
@endphp

<section class="card">
    <h2>Status
        @if ($health)<span @class(['pill', 'good' => $health->healthy, 'bad' => ! $health->healthy])>{{ $health->healthy ? 'healthy' : 'unhealthy' }}</span>@endif
    </h2>
    @if ($health && ! $health->healthy)
        <p class="bad">Last check {{ $health->checked_at->diffForHumans() }}: {{ $health->detail }}</p>
    @endif
    <dl>
        <dt>Primary domain</dt><dd>@if ($primary)<a class="mono" href="http://{{ $primary }}/" rel="noreferrer">{{ $primary }}</a> <span class="muted">(HTTP until HTTPS is set up)</span>@else — @endif</dd>
        <dt>Live release</dt><dd class="mono">{{ $currentRelease ?? 'none yet' }}</dd>
        <dt>Last deployment</dt><dd>
            @if ($lastDeployment)
                <a href="{{ route('deployments.show', $lastDeployment) }}">#{{ $lastDeployment->id }}</a>
                <span @class(['pill', 'good' => $lastDeployment->status === 'successful', 'bad' => in_array($lastDeployment->status, ['failed', 'rolled_back'], true), 'wait' => in_array($lastDeployment->status, ['pending', 'running'], true)])>{{ $lastDeployment->status }}</span>
                <span class="muted">{{ $lastDeployment->trigger }} by {{ $lastDeployment->requested_by }}, {{ $lastDeployment->created_at?->diffForHumans() }}</span>
            @else <span class="muted">none</span> @endif
        </dd>
        <dt>Source</dt><dd><span class="mono">{{ $application->repository_url }}</span> · branch <span class="mono">{{ $application->repository_branch }}</span></dd>
        <dt>Database</dt><dd>@if ($record['database'] ?? null)<span class="mono">{{ $record['database']['name'] }}</span>@else<span class="muted">none</span>@endif</dd>
        @if ($application->type === 'laravel')
            <dt>Workers</dt><dd>{{ $workerCount }} queue worker(s) · scheduler {{ ($record['scheduler'] ?? false) ? 'on' : 'off' }}
                @if ($application->initial_workers || $application->initial_scheduler)<span class="muted">(chosen at creation: they start after the first successful deployment)</span>@endif</dd>
        @endif
    </dl>
</section>

<section class="card">
    <h2>Actions</h2>
    <div class="actions">
        <form method="POST" action="{{ route('deployments.store', $application) }}" class="inline">
            @csrf
            <label class="check"><input type="checkbox" name="migrate" value="1"> run migrations</label>
            <label class="check"><input type="checkbox" name="skip_assets" value="1"> skip the npm build</label>
            <button type="submit">Deploy now</button>
        </form>
        @if ($previousRelease)
            <form method="POST" action="{{ route('deployments.revert', $application) }}">
                @csrf
                <input type="hidden" name="release" value="{{ $previousRelease }}">
                <button type="submit" class="secondary" title="Points the site back at {{ $previousRelease }}; nothing is rebuilt, migrations are not reversed">Roll back to {{ $previousRelease }}</button>
            </form>
        @endif
        @if ($application->type === 'laravel' && $workerCount > 0)
            <form method="POST" action="{{ route('workers.restart', $application) }}">
                @csrf
                <button type="submit" class="secondary">Restart workers</button>
            </form>
        @endif
        <a class="button secondary small" href="{{ route('environment.edit', $application) }}">Edit environment</a>
        <a class="button secondary small" href="{{ route('databases.show', $application) }}">Database</a>
        <a class="button secondary small" href="{{ route('domains.index', $application) }}">Domains</a>
        <a class="button secondary small" href="{{ route('logs.show', $application) }}">Logs</a>
        <a class="button secondary small" href="{{ route('backups.index', $application) }}">Backups</a>
        <a class="button secondary small" href="{{ route('settings.edit', $application) }}">Settings</a>
    </div>
</section>

<section class="card">
    <h2>Deploy key and webhook</h2>
    <dl>
        <dt>Deploy key</dt><dd>
            @if ($deployKey)
                <pre class="wrap">{{ $deployKey['public_key'] }}</pre>
                <span class="muted">{{ $deployKey['fingerprint'] }} — add it to the repository as a <strong>read-only</strong> deploy key. The private key never leaves this server.</span>
            @else — @endif
        </dd>
        <dt>Push webhook</dt><dd>
            <span class="mono">{{ $webhookBase }}/hooks/github/{{ $application->slug }}</span> (GitHub) ·
            <span class="mono">{{ $webhookBase }}/hooks/gitlab/{{ $application->slug }}</span> (GitLab)<br>
            <span class="muted">The secret is shown on the server only: <span class="mono">php artisan cloudops:app:webhook {{ $application->slug }}</span>.
            Webhook deployments run migrations: {{ $application->migrate_on_deploy ? 'yes' : 'no' }}.</span>
        </dd>
        <dt>Linux user</dt><dd class="mono">co-{{ $application->slug }}</dd>
    </dl>
</section>
@endsection
