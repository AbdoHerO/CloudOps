@extends('layouts.app')
@section('title', $application->label())
@section('content')
@include('applications._header')

@php
    $primary = $application->primaryHostname();
    $workerCount = (int) ($record['workers']['count'] ?? 0);
    $tls = is_array($record['tls'] ?? null) ? $record['tls'] : [];
    $published = $application->status === 'deployed';
@endphp

@if ($application->suspended_at)
    <x-alert tone="warn" class="mb-5" title="This website is suspended.">Since {{ $application->suspended_at->diffForHumans() }}, its addresses show "temporarily unavailable"; {{ $application->hasRuntime() ? 'its Node.js process is stopped' : 'queue workers and the scheduler are stopped' }}. Nothing was deleted. @can('delete', $application)<a href="{{ route('settings.edit', $application) }}">Resume it in Settings</a>.@endcan</x-alert>
@endif

<div class="stats">
    <div class="stat">
        <div class="stat-label"><x-icon name="activity" :size="15" /> Health</div>
        <div class="mt-2">
            @if ($health)
                <x-badge :tone="$health->healthy ? 'ok' : 'bad'">{{ $health->healthy ? 'Healthy' : 'Not responding correctly' }}</x-badge>
                <div class="stat-note mt-2">checked {{ $health->checked_at->diffForHumans() }}</div>
            @else
                <x-badge>Not checked yet</x-badge>
                <div class="stat-note mt-2">checked every 5 minutes once published</div>
            @endif
        </div>
    </div>
    <div class="stat">
        <div class="stat-label"><x-icon name="lock" :size="15" /> HTTPS</div>
        <div class="mt-2">
            @if ($primary && isset($tls[$primary]))
                <x-badge tone="ok">Secure</x-badge><div class="stat-note mt-2">until {{ substr((string) $tls[$primary]['not_after'], 0, 10) }}, renewed automatically</div>
            @else
                <x-badge tone="warn">Not secured</x-badge><div class="stat-note mt-2"><a href="{{ route('domains.index', $application) }}">Domains</a> shows how</div>
            @endif
        </div>
    </div>
    <div class="stat">
        <div class="stat-label"><x-icon name="rocket" :size="15" /> Live version</div>
        <div class="mt-2 text-[15px] font-semibold">{{ $currentRelease ? (\App\Support\Release::time($currentRelease)?->diffForHumans() ?? $currentRelease) : 'Not published yet' }}</div>
        <div class="stat-note mono">{{ $currentRelease ?? '—' }}</div>
    </div>
    @if ($application->hasRuntime())
    <div class="stat">
        <div class="stat-label"><x-icon name="hexagon" :size="15" /> Node.js process</div>
        <div class="mt-2">
            @include('applications._runtime-state')
            <div class="stat-note mt-2">limit {{ $runtime['memory_mb'] ?? ($record['runtime']['memory_mb'] ?? '—') }} MB · restarts by itself if it crashes</div>
        </div>
    </div>
    @elseif ($application->isStatic())
    <div class="stat">
        <div class="stat-label"><x-icon name="app-window" :size="15" /> Publishing</div>
        <div class="mt-2 text-[15px] font-semibold">{{ ($record['document_root'] ?? $application->document_root) === '.' ? 'Repository root' : ($record['document_root'] ?? $application->document_root).'/' }}</div>
        <div class="stat-note">{{ ($record['spa_fallback'] ?? false) ? 'single-page app: every address opens index.html' : 'files only; a missing page answers 404' }}</div>
    </div>
    @else
    <div class="stat">
        <div class="stat-label"><x-icon name="database" :size="15" /> Database</div>
        <div class="mt-2">
            @if ($record['database'] ?? null)
                <x-badge tone="ok">Connected</x-badge><div class="stat-note mono mt-2">{{ $record['database']['name'] }}</div>
            @else
                <x-badge>None</x-badge><div class="stat-note mt-2"><a href="{{ route('databases.show', $application) }}">Create one</a></div>
            @endif
        </div>
    </div>
    @endif
</div>

@if ($health && ! $health->healthy)
    <x-alert tone="bad" class="section" title="Your website is not responding correctly.">The last check, {{ $health->checked_at->diffForHumans() }}, said: {{ $health->detail }}. <a href="{{ route('logs.show', $application) }}">Open the logs</a> to see why.</x-alert>
@endif

@unless ($published)
    <div class="section card">
        <div class="card-head"><h2>Publish your website</h2><span class="text-xs muted">3 steps</span></div>
        <ol class="card-pad grid gap-5">
            @if ($application->isUploaded())
            <li class="flex gap-4">
                <span class="grid h-7 w-7 flex-none place-items-center rounded-full bg-brand-soft text-[13px] font-semibold text-brand">1</span>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">Upload your website's files</div>
                    <p class="mt-1 soft">On the <a href="{{ route('files.index', ['application' => $application, 'area' => 'source']) }}">Files</a> page, upload them (or a ZIP, then extract it) into Website files. Or start again from <a href="{{ route('import.create') }}">a ZIP</a>.</p>
                </div>
            </li>
            @else
            <li class="flex gap-4">
                <span class="grid h-7 w-7 flex-none place-items-center rounded-full bg-brand-soft text-[13px] font-semibold text-brand">1</span>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">Give CloudOps read access to your repository</div>
                    <p class="mt-1 soft">In your Git provider, add this key as a <strong>read-only deploy key</strong> (GitHub: repository → Settings → Deploy keys → Add). It lets this server download your code and nothing else.</p>
                    @if ($deployKey)
                        <div class="mt-3 flex items-start gap-2">
                            <pre class="code-block mono min-w-0 flex-1" id="deploy-key">{{ $deployKey['public_key'] }}</pre>
                            <button type="button" class="btn btn-secondary btn-sm" data-copy-from="#deploy-key" aria-label="Copy the deploy key"><x-icon name="copy" :size="14" /> Copy</button>
                        </div>
                    @endif
                    <p class="mt-2 text-xs muted">A public repository over https:// needs no key.</p>
                </div>
            </li>
            @endif
            <li class="flex gap-4">
                <span class="grid h-7 w-7 flex-none place-items-center rounded-full bg-brand-soft text-[13px] font-semibold text-brand">2</span>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">Point your domain to this server</div>
                    <p class="mt-1 soft">The <a href="{{ route('domains.index', $application) }}">Domains</a> page shows the DNS record to create and checks it for you.</p>
                </div>
            </li>
            <li class="flex gap-4">
                <span class="grid h-7 w-7 flex-none place-items-center rounded-full bg-brand-soft text-[13px] font-semibold text-brand">3</span>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">Deploy</div>
                    <p class="mt-1 soft">@if ($application->isUploaded())CloudOps copies the uploaded files @else CloudOps downloads branch <span class="mono">{{ $application->repository_branch }}</span>@endif, installs it, checks it works, and only then puts it online.</p>
                    @can('operate', $application)
                    <form method="POST" action="{{ route('deployments.store', $application) }}" class="mt-3">
                        @csrf
                        <button type="submit" class="btn btn-primary" data-loading="Starting…"><x-icon name="rocket" :size="16" /> Deploy now</button>
                    </form>
                    @endcan
                </div>
            </li>
        </ol>
    </div>
@endunless

<div class="section grid gap-5 lg:grid-cols-3">
    <div class="card lg:col-span-2">
        <div class="card-head"><h2>Deploy a new version</h2></div>
        @can('operate', $application)
        <form method="POST" action="{{ route('deployments.store', $application) }}" class="card-pad grid gap-4">
            @csrf
            <p class="soft">@if ($application->isUploaded())Publishes the files in <a href="{{ route('files.index', ['application' => $application, 'area' => 'source']) }}">Website files</a>@else Builds branch <span class="mono">{{ $application->repository_branch }}</span> of <span class="mono break-all">{{ $application->repository_url }}</span>@endif beside the live version and switches only when it answers correctly. If it fails after the switch, the previous version comes back automatically.</p>
            @if ($application->runsPhp())
            <div class="flex flex-wrap gap-x-6 gap-y-3">
                <label class="check"><input type="checkbox" name="migrate" value="1"> <span>Update the database structure <span class="block text-xs muted">runs the application's migrations; never undone automatically</span></span></label>
                <label class="check"><input type="checkbox" name="skip_assets" value="1"> <span>Skip the front-end build <span class="block text-xs muted">faster when only PHP changed</span></span></label>
            </div>
            @elseif ($application->isNextJs())
            <p class="text-[13px] soft">Runs <span class="mono">npm ci</span> and <span class="mono">next build</span>, starts the new version beside the live one and moves the traffic only once it answers its health check.</p>
            @elseif ($application->hasRuntime())
            <p class="text-[13px] soft">Runs <span class="mono">npm ci</span> (and <span class="mono">npm run build</span> when the project has one), starts the new version with <span class="mono">npm start</span> beside the live one and moves the traffic only once it answers its health check.</p>
            @endif
            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="btn btn-primary" data-loading="Starting…"><x-icon name="rocket" :size="16" /> Deploy now</button>
                @if ($previousRelease)
                    <button type="submit" form="rollback-form" class="btn btn-secondary"><x-icon name="rotate-ccw" :size="16" /> Roll back to the previous version</button>
                @endif
                @if ($application->type === 'laravel' && $workerCount > 0)
                    <button type="submit" form="restart-workers-form" class="btn btn-ghost"><x-icon name="refresh-cw" :size="16" /> Restart workers</button>
                @endif
                @if ($application->hasRuntime() && ($runtime['state'] ?? '') === 'running')
                    <button type="submit" form="restart-runtime-form" class="btn btn-ghost" data-loading="Restarting…"><x-icon name="refresh-cw" :size="16" /> Restart</button>
                @endif
            </div>
        </form>
        @else
        <p class="card-pad soft">You follow this website's deployments; deploying needs the Developer or Owner role in its hosting account.</p>
        @endcan
        @if ($previousRelease)
            @can('operate', $application)
            <form id="rollback-form" method="POST" action="{{ route('deployments.revert', $application) }}" data-confirm="The website switches back to the version deployed before ({{ $previousRelease }}). Nothing is rebuilt and the database is not changed." data-confirm-title="Roll back to the previous version?" data-confirm-label="Roll back">
                @csrf
                <input type="hidden" name="release" value="{{ $previousRelease }}">
            </form>
            @endcan
        @endif
        @if ($application->type === 'laravel' && $workerCount > 0)
            @can('operate', $application)
            <form id="restart-workers-form" method="POST" action="{{ route('workers.restart', $application) }}">@csrf</form>
            @endcan
        @endif
        @if ($application->hasRuntime() && ($runtime['state'] ?? '') === 'running')
            @can('operate', $application)
            <form id="restart-runtime-form" method="POST" action="{{ route('settings.restart', $application) }}">@csrf</form>
            @endcan
        @endif
    </div>

    <div class="card">
        <div class="card-head"><h2>Latest deployment</h2></div>
        <div class="card-pad">
            @if ($lastDeployment)
                <div class="flex items-center justify-between gap-3">
                    <a href="{{ route('deployments.show', $lastDeployment) }}" class="font-medium">#{{ $lastDeployment->id }}</a>
                    <x-status :value="$lastDeployment->status" />
                </div>
                <dl class="kv mt-4 text-[13px]">
                    <dt>Started</dt><dd>{{ $lastDeployment->created_at?->diffForHumans() }}</dd>
                    <dt>By</dt><dd>{{ $lastDeployment->actorLabel() }}</dd>
                    <dt>Duration</dt><dd>{{ $lastDeployment->duration() ?? '—' }}</dd>
                </dl>
                <a class="btn btn-ghost btn-sm mt-4" href="{{ route('deployments.index', $application) }}">All deployments <x-icon name="arrow-right" :size="14" /></a>
            @else
                <p class="soft">No deployment yet.</p>
            @endif
        </div>
    </div>
</div>

@if ($activity->isNotEmpty())
<div class="section card">
    <div class="card-head"><h2>Recent activity</h2><a class="text-[13px]" href="{{ route('audit.index', ['website' => $application->slug]) }}">All activity <x-icon name="arrow-right" :size="13" class="inline" /></a></div>
    <div class="divide">
        @foreach ($activity as $entry)
            <div class="flex items-start justify-between gap-4 px-[22px] py-3 text-[13px]">
                <span class="min-w-0">@if ($entry->outcome !== 'ok')<x-badge tone="bad" class="mr-1.5">Failed</x-badge>@endif{{ $entry->summary }}</span>
                <span class="flex-none text-right text-xs muted">{{ $entry->who() }}<br>{{ $entry->created_at?->diffForHumans() }}</span>
            </div>
        @endforeach
    </div>
</div>
@endif

<details class="section card">
    <summary class="card-head cursor-pointer list-none"><h2>Connection details</h2><span class="flex items-center gap-2 text-xs muted">Deploy key, webhook, system user <x-icon name="chevron-down" :size="15" /></span></summary>
    <dl class="kv card-pad">
        <dt>Deploy key</dt>
        <dd>
            @if ($deployKey)
                <pre class="code-block mono">{{ $deployKey['public_key'] }}</pre>
                <div class="mt-1 text-xs muted">{{ $deployKey['fingerprint'] }} · read-only access to the repository; the private half never leaves the server</div>
            @else — @endif
        </dd>
        <dt>Push webhook</dt>
        <dd>
            <div class="mono text-[13px]">{{ $webhookBase }}/hooks/github/{{ $application->slug }}</div>
            <div class="mono text-[13px]">{{ $webhookBase }}/hooks/gitlab/{{ $application->slug }}</div>
            <div class="mt-1 text-xs muted">Deploys automatically on push. The secret is shown on the server only (<span class="mono">php artisan cloudops:app:webhook {{ $application->slug }}</span>). Webhook deployments update the database structure: {{ $application->migrate_on_deploy ? 'yes' : 'no' }}.</div>
        </dd>
        <dt>System user</dt><dd class="mono">co-{{ $application->slug }}</dd>
    </dl>
</details>
@endsection
