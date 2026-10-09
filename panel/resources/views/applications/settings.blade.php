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
            <label class="check"><input type="checkbox" name="migrate_on_deploy" value="1" @checked(old('migrate_on_deploy', $application->migrate_on_deploy))> <span>{{ $application->isUploaded() ? 'Update the database structure at every deployment' : 'Update the database structure on automatic deployments (from Git pushes)' }}</span></label>
        </div>
        <div class="card-foot">
            <span class="text-xs muted">@error('settings'){{ $message }}@enderror</span>
            <button type="submit" class="btn btn-primary" data-loading="Saving…"><x-icon name="save" :size="16" /> Save changes</button>
        </div>
    </form>

    <div class="card self-start">
        <div class="card-head"><h2>Runtime</h2></div>
        <dl class="kv card-pad">
            <dt>Type</dt><dd>{{ $application->type === 'laravel' ? 'Laravel' : 'PHP' }}</dd>
            <dt>PHP</dt><dd>{{ $application->php_version }}</dd>
            <dt>Processes</dt><dd class="soft">at most 5 PHP processes</dd>
            <dt>Public folder</dt><dd class="mono">{{ $application->document_root }}</dd>
            <dt>Linux user</dt><dd class="mono">co-{{ $application->slug }}</dd>
            <dt>Created</dt><dd class="soft">{{ $application->created_at?->format('Y-m-d') }}</dd>
        </dl>
    </div>
</div>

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
        <label class="check"><input type="checkbox" name="delete_backups" value="1"> <span>Also delete its backups <span class="muted">(otherwise they stay on the server)</span></span></label>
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
