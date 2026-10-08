@extends('layouts.app')
@section('title', $application->label().' database')
@section('content')
@include('applications._header')

<section class="card">
    <h2>MySQL database</h2>
    @if ($database && $database['exists'])
        <dl>
            <dt>Database</dt><dd class="mono">{{ $database['database'] }}</dd>
            <dt>Username</dt><dd class="mono">{{ $database['user'] }}</dd>
            <dt>Host</dt><dd class="mono">localhost <span class="muted">(Unix socket /run/mysqld/mysqld.sock; MySQL listens on this server only)</span></dd>
            <dt>Port</dt><dd class="mono">3306</dd>
            <dt>Password</dt><dd class="muted">in the application's .env only (<span class="mono">DB_PASSWORD</span>); the panel never sees it</dd>
            <dt>Size</dt><dd>{{ $database['tables'] }} table(s), {{ number_format($database['size_bytes'] / 1048576, 1) }} MiB</dd>
            <dt>Privileges</dt><dd class="muted">on this database only; no global privilege</dd>
        </dl>
        <div class="actions spaced">
            <form method="POST" action="{{ route('databases.rotate', $application) }}">
                @csrf
                <button type="submit" class="small secondary">Reset password</button>
            </form>
            <span class="muted">A new password is generated and written to the .env; the live release picks it up.</span>
        </div>
    @elseif ($database)
        <p class="muted">No database. Creating one adds <span class="mono">{{ $database['database'] }}</span> and a MySQL user of the same name with access to it only, and writes the DB_ settings into the application's <span class="mono">.env</span>.</p>
        <form method="POST" action="{{ route('databases.store', $application) }}" class="inline">
            @csrf
            <button type="submit">Create database</button>
        </form>
    @endif
</section>

@if ($database && $database['exists'])
<section class="card danger">
    <h2>Drop the database</h2>
    <form method="POST" action="{{ route('databases.destroy', $application) }}" class="inline">
        @csrf
        @method('DELETE')
        <label for="confirm_database">Type <span class="mono">{{ $application->slug }}</span> to drop the database, its user and all its data</label>
        <input id="confirm_database" name="confirm_database" required autocomplete="off">
        <button type="submit" class="small danger">Drop database</button>
    </form>
</section>
@endif
@endsection
