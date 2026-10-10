@extends('layouts.app')
@section('title', $application->label().' settings')
@section('content')
@include('applications._header')

<div class="grid gap-5 lg:grid-cols-3">
    <form method="POST" action="{{ route('settings.update', $application) }}" class="card lg:col-span-2">
        @csrf
        @method('PUT')
        <div class="card-head">
            <div>
                <h2>General</h2>
                <p class="mt-1 text-[13px] soft">Source changes apply from the next deployment.</p>
            </div>
        </div>
        <div class="card-pad grid gap-5">
            <div class="field">
                <label class="label" for="name">Display name</label>
                <input class="input" id="name" name="name" value="{{ old('name', $application->name) }}" maxlength="80" placeholder="{{ $application->slug }}">
                <span class="help">Shown in the panel only. The website's identifier stays <span class="mono">{{ $application->slug }}</span>.</span>
            </div>
            <div class="form-grid">
                @if ($application->isUploaded())
                <div class="field sm:col-span-2">
                    <span class="label">Source</span>
                    <p class="text-[13px] soft">The files in <a href="{{ route('files.index', ['application' => $application, 'area' => 'source']) }}">Website files</a>: each deployment publishes them.</p>
                </div>
                @else
                <div class="field sm:col-span-2">
                    <label class="label" for="repository_url">Git repository</label>
                    <input class="input mono" id="repository_url" name="repository_url" value="{{ old('repository_url', $application->repository_url) }}" required maxlength="300">
                    <span class="help">A public <span class="mono">https://</span> address, or <span class="mono">git@github.com:owner/repo.git</span> for a private repository (with this website's deploy key). Never an address containing a password.</span>
                </div>
                <div class="field">
                    <label class="label" for="branch">Branch</label>
                    <input class="input mono" id="branch" name="branch" value="{{ old('branch', $application->repository_branch) }}" required maxlength="100">
                </div>
                @endif
                <div class="field">
                    <label class="label" for="health_path">Health check page</label>
                    <input class="input mono" id="health_path" name="health_path" value="{{ old('health_path', $application->health_path) }}" required maxlength="200">
                    <span class="help">Checked before a new version goes live; an error answer stops the deployment.</span>
                </div>
            </div>
            @if ($application->type === 'laravel')
            <label class="check"><input type="checkbox" name="migrate_on_deploy" value="1" @checked(old('migrate_on_deploy', $application->migrate_on_deploy))> <span>{{ $application->isUploaded() ? 'Update the database structure at every deployment' : 'Update the database structure on automatic deployments (from Git pushes)' }}</span></label>
            @endif
        </div>
        <div class="card-foot">
            <span class="text-xs muted">@error('settings'){{ $message }}@enderror</span>
            <button type="submit" class="btn btn-primary" data-loading="Saving…"><x-icon name="save" :size="16" /> Save changes</button>
        </div>
    </form>

    <div class="card self-start">
        <div class="card-head"><h2>Runtime</h2></div>
        <dl class="kv card-pad">
            <dt>Type</dt><dd>{{ $application->typeLabel() }}</dd>
            @if ($application->runsPhp())
                <dt>PHP</dt><dd>{{ $application->php_version }}</dd>
                <dt>Processes</dt><dd class="soft">at most 5 PHP processes</dd>
                <dt>Public folder</dt><dd class="mono">{{ $application->document_root }}</dd>
            @elseif ($application->isStatic())
                <dt>Served</dt><dd class="soft">files only, by Nginx (no PHP, no process)</dd>
                <dt>Public folder</dt><dd class="mono">{{ $application->document_root === '.' ? 'repository root' : $application->document_root.'/' }}</dd>
            @else
                <dt>Process</dt><dd class="soft">{{ $application->isNextJs() ? 'next start' : 'npm start' }}, behind Nginx</dd>
                <dt>State</dt><dd>@include('applications._runtime-state')</dd>
                <dt>Memory limit</dt><dd>{{ $runtime['memory_mb'] ?? ($record['runtime']['memory_mb'] ?? '—') }} MB</dd>
            @endif
            <dt>Linux user</dt><dd class="mono">co-{{ $application->slug }}</dd>
            <dt>Created</dt><dd class="soft">{{ $application->created_at?->format('Y-m-d') }}</dd>
        </dl>
    </div>
</div>

@if ($application->isStatic())
<form method="POST" action="{{ route('settings.hosting', $application) }}" class="section card">
    @csrf
    @method('PUT')
    <div class="card-head">
        <div>
            <h2>Publishing</h2>
            <p class="mt-1 text-[13px] soft">Which folder visitors see, and how addresses without a file are answered. Applied at once, without a deployment.</p>
        </div>
    </div>
    <div class="card-pad grid gap-5">
        <div class="field max-w-sm">
            <label class="label" for="document_root">Folder to publish</label>
            <select class="select" id="document_root" name="document_root">
                @foreach (['.' => 'The repository root', 'dist' => 'dist/ (Vite, Vue, React with Vite)', 'build' => 'build/ (Create React App)', 'out' => 'out/ (Next.js static export)', 'public' => 'public/'] as $value => $label)
                    <option value="{{ $value }}" @selected(old('document_root', $record['document_root'] ?? $application->document_root) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <span class="help">A folder made by the build exists once a deployment has built it: change the folder, then deploy.</span>
        </div>
        <label class="check"><input type="checkbox" name="spa_fallback" value="1" @checked(old('spa_fallback', $record['spa_fallback'] ?? false))> <span><strong class="font-medium">Single-page app</strong><br><span class="text-[13px] soft">Addresses that are not files open <span class="mono">index.html</span> (React Router, Vue Router). Off: a missing page answers 404 (with your <span class="mono">404.html</span> when there is one).</span></span></label>
    </div>
    <div class="card-foot">
        <span class="text-xs muted">@error('hosting'){{ $message }}@enderror</span>
        <button type="submit" class="btn btn-primary" data-loading="Saving…"><x-icon name="save" :size="16" /> Save</button>
    </div>
</form>
@endif

@if ($application->hasRuntime())
<div class="section grid gap-5 lg:grid-cols-2">
    <form method="POST" action="{{ route('settings.hosting', $application) }}" class="card">
        @csrf
        @method('PUT')
        <div class="card-head">
            <div>
                <h2>Memory</h2>
                <p class="mt-1 text-[13px] soft">The most memory the Node.js process may use. A running website restarts on the new limit without downtime.</p>
            </div>
        </div>
        <div class="card-pad">
            <div class="field max-w-xs">
                <label class="label" for="memory_mb">Memory limit</label>
                <select class="select" id="memory_mb" name="memory_mb">
                    @foreach ([256, 512, 1024, 2048] as $mb)
                        <option value="{{ $mb }}" @selected((int) old('memory_mb', $runtime['memory_mb'] ?? ($record['runtime']['memory_mb'] ?? 512)) === $mb)>{{ $mb >= 1024 ? ($mb / 1024).' GB' : $mb.' MB' }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="card-foot">
            <span class="text-xs muted">@error('hosting'){{ $message }}@enderror</span>
            <button type="submit" class="btn btn-primary" data-loading="Saving…"><x-icon name="save" :size="16" /> Save</button>
        </div>
    </form>
    <div class="card">
        <div class="card-head">
            <div>
                <h2>Restart</h2>
                <p class="mt-1 text-[13px] soft">Starts a fresh process with the live version; it takes the traffic once it answers its health check, then the old one stops. Visitors notice nothing. Changing the environment variables restarts it the same way.</p>
            </div>
        </div>
        <form method="POST" action="{{ route('settings.restart', $application) }}" class="card-pad">
            @csrf
            <button type="submit" class="btn btn-secondary" data-loading="Restarting…" @disabled(($runtime['state'] ?? '') !== 'running')><x-icon name="refresh-cw" :size="16" /> Restart the website</button>
            @error('runtime')<p class="mt-2 text-[13px] text-bad">{{ $message }}</p>@enderror
            @if (($runtime['state'] ?? '') !== 'running')
                <p class="mt-2 text-[13px] soft">{{ ($runtime['state'] ?? '') === 'not_deployed' ? 'Deploy the website first.' : 'Nothing is running to restart.' }}</p>
            @endif
        </form>
    </div>
</div>
@endif

@can('delete', $application)
@if ($application->suspended_at)
<div class="section card">
    <div class="card-head">
        <div>
            <h2>Suspended</h2>
            <p class="mt-1 text-[13px] soft">Since {{ $application->suspended_at->diffForHumans() }}: every address shows "temporarily unavailable" (HTTP 503), and {{ $application->hasRuntime() ? 'its Node.js process is stopped' : 'queue workers and the scheduler are stopped' }}. Nothing was deleted.</p>
        </div>
        <x-badge tone="warn">Suspended</x-badge>
    </div>
    <form method="POST" action="{{ route('applications.resume', $application) }}" class="card-pad">
        @csrf
        <button type="submit" class="btn btn-primary" data-loading="Resuming…"><x-icon name="play" :size="16" /> Resume the website</button>
    </form>
</div>
@else
<div class="section card">
    <div class="card-head">
        <div>
            <h2>Suspend this website</h2>
            <p class="mt-1 text-[13px] soft">Takes it offline without deleting anything: every address shows "temporarily unavailable" (HTTP 503, over HTTPS); {{ $application->hasRuntime() ? 'its Node.js process stops' : 'queue workers and the scheduler stop' }}; deployments wait. Files, database, backups, certificates and settings stay. Resume it here at any time.</p>
        </div>
    </div>
    <form method="POST" action="{{ route('applications.suspend', $application) }}" class="card-pad flex flex-wrap items-end gap-3" data-confirm="{{ $application->label() }} goes offline until you resume it. Nothing is deleted." data-confirm-title="Suspend {{ $application->label() }}?" data-confirm-label="Suspend">
        @csrf
        <div class="field min-w-[240px] flex-1 sm:max-w-sm">
            <label class="label" for="confirm_suspend">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
            <input class="input" id="confirm_suspend" name="confirm_suspend" required autocomplete="off">
        </div>
        <button type="submit" class="btn btn-secondary"><x-icon name="pause" :size="16" /> Suspend</button>
    </form>
</div>
@endif
@endcan

@can('delete', $application)
<div class="section card card-danger">
    <div class="card-head">
        <div>
            <h2>Delete this website</h2>
            <p class="mt-1 text-[13px] soft">Stops its workers and scheduler and removes its files, settings, logs, certificates and deployment history. This cannot be undone.</p>
        </div>
    </div>
    <form method="POST" action="{{ route('applications.destroy', $application) }}" class="card-pad grid gap-4" data-confirm="{{ $application->label() }} and its files are removed from the server for good." data-confirm-title="Delete {{ $application->label() }}?" data-confirm-label="Delete for good" data-confirm-danger>
        @csrf
        @method('DELETE')
        @if ($record['database'] ?? null)
            <label class="check"><input type="checkbox" name="drop_database" value="1"> <span>Also delete its database <span class="mono">{{ $record['database']['name'] }}</span> and all its data <span class="muted">(required: a website with a database cannot be deleted otherwise)</span></span></label>
        @endif
        <label class="check"><input type="checkbox" name="delete_backups" value="1"> <span>Also delete its backups <span class="muted">(otherwise a final backup is taken first, and they are kept: Settings → Kept backups)</span></span></label>
        <div class="flex flex-wrap items-end gap-3">
            <div class="field min-w-[240px] flex-1 sm:max-w-sm">
                <label class="label" for="confirm">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
                <input class="input" id="confirm" name="confirm" required autocomplete="off">
            </div>
            <button type="submit" class="btn btn-danger"><x-icon name="trash-2" :size="16" /> Delete website</button>
        </div>
    </form>
</div>
@endcan
@endsection
