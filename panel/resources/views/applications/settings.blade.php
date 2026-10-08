@extends('layouts.app')
@section('title', $application->label().' settings')
@section('content')
@include('applications._header')

<section class="card">
    <h2>Settings</h2>
    <form method="POST" action="{{ route('settings.update', $application) }}">
        @csrf
        @method('PUT')
        <label for="name">Display name</label>
        <input id="name" name="name" value="{{ old('name', $application->name) }}" maxlength="80" placeholder="{{ $application->slug }}">

        <label for="repository_url">Git repository</label>
        <input id="repository_url" name="repository_url" value="{{ old('repository_url', $application->repository_url) }}" required maxlength="300">
        <p class="muted">https://host/path (public) or git@github.com:owner/repo.git (private, with this application's deploy key). Never a URL with credentials in it.</p>

        <label for="branch">Branch</label>
        <input id="branch" name="branch" value="{{ old('branch', $application->repository_branch) }}" required maxlength="100">

        <label for="health_path">Health check path</label>
        <input id="health_path" name="health_path" value="{{ old('health_path', $application->health_path) }}" required maxlength="200">
        <p class="muted">Requested before and after the switch to a new release; anything but a 2xx/3xx answer stops the deployment.</p>

        <label class="check spaced"><input type="checkbox" name="migrate_on_deploy" value="1" @checked(old('migrate_on_deploy', $application->migrate_on_deploy))> webhook deployments run migrations</label>

        <dl class="spaced">
            <dt>Type</dt><dd>{{ $application->type }}</dd>
            <dt>PHP</dt><dd>{{ $application->php_version }} <span class="muted">(pool {{ $application->slug }}, at most 5 PHP processes)</span></dd>
            <dt>Document root</dt><dd class="mono">{{ $application->document_root }}</dd>
        </dl>
        <button type="submit">Save</button>
    </form>
</section>

<section class="card danger">
    <h2>Delete the application</h2>
    <p>Stops and removes its queue workers and scheduler, then its Linux user, files, PHP-FPM pool, Nginx site, logs, certificates and deployment records. It cannot be undone.</p>
    <form method="POST" action="{{ route('applications.destroy', $application) }}">
        @csrf
        @method('DELETE')
        @if ($record['database'] ?? null)
            <label class="check"><input type="checkbox" name="drop_database" value="1"> also drop its database <span class="mono">{{ $record['database']['name'] }}</span> and all its data (required: an application with a database cannot be deleted otherwise)</label>
        @endif
        <label class="check spaced"><input type="checkbox" name="delete_backups" value="1"> also delete its local backups (otherwise they stay in /var/lib/cloudops/backups/{{ $application->slug }})</label>
        <label for="confirm">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
        <div class="actions">
            <input id="confirm" name="confirm" required autocomplete="off">
            <button type="submit" class="danger">Delete application</button>
        </div>
    </form>
</section>
@endsection
