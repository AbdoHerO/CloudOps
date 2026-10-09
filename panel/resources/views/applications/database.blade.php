@extends('layouts.app')
@section('title', $application->label().' database')
@section('content')
@include('applications._header')

@if ($database && $database['exists'])
    <div class="grid gap-5 lg:grid-cols-3">
        <div class="card lg:col-span-2">
            <div class="card-head">
                <div class="flex items-center gap-3">
                    <span class="grid h-10 w-10 place-items-center rounded-[11px] bg-brand-soft text-brand"><x-icon name="database" :size="19" /></span>
                    <div><h2>MySQL database</h2><p class="text-[13px] soft">Connected to this website. Only this website can use it.</p></div>
                </div>
                <x-badge tone="ok">Ready</x-badge>
            </div>
            <dl class="kv card-pad">
                <dt>Database</dt><dd class="mono">{{ $database['database'] }}</dd>
                <dt>Username</dt><dd class="mono">{{ $database['user'] }}</dd>
                <dt>Host</dt><dd><span class="mono">localhost</span> <span class="text-xs muted">· this server only (Unix socket /run/mysqld/mysqld.sock)</span></dd>
                <dt>Port</dt><dd class="mono">3306</dd>
                <dt>Password</dt><dd class="soft"><x-icon name="lock" :size="13" class="inline" /> hidden, stored in the website's settings (<span class="mono">DB_PASSWORD</span>)</dd>
                <dt>Size</dt><dd>{{ $database['tables'] }} table(s), {{ number_format($database['size_bytes'] / 1048576, 1) }} MiB</dd>
                <dt>Access</dt><dd class="soft">this database only, no access to any other</dd>
            </dl>
        </div>
        <div class="grid content-start gap-5">
            <div class="card">
                <div class="card-head"><h2>Password</h2></div>
                <div class="card-pad grid gap-3">
                    <p class="text-[13px] soft">A new random password is generated and saved in the website's settings; the website switches to it at once.</p>
                    <form method="POST" action="{{ route('databases.rotate', $application) }}" data-confirm="The website keeps working: it switches to the new password immediately." data-confirm-title="Reset the database password?" data-confirm-label="Reset password">
                        @csrf
                        <button type="submit" class="btn btn-secondary w-full" data-loading="Resetting…"><x-icon name="refresh-cw" :size="15" /> Reset password</button>
                    </form>
                </div>
            </div>
            @can('delete', $application)
            <div class="card card-danger">
                <div class="card-head"><h2>Delete the database</h2></div>
                <form method="POST" action="{{ route('databases.destroy', $application) }}" class="card-pad grid gap-3" data-confirm="Every table and every row is deleted for good. Make a backup first if you may need the data." data-confirm-title="Delete the database?" data-confirm-label="Delete for good" data-confirm-danger>
                    @csrf
                    @method('DELETE')
                    <label class="label" for="confirm_database">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
                    <input class="input" id="confirm_database" name="confirm_database" required autocomplete="off">
                    <button type="submit" class="btn btn-danger">Delete database</button>
                </form>
            </div>
            @endcan
        </div>
    </div>
@elseif ($database)
    <div class="card">
        <x-empty icon="database" title="No database yet">
            Create a MySQL database for this website in one click. CloudOps creates <span class="mono">{{ $database['database'] }}</span> with its own user and a random password, and writes the connection settings into the website for you.
            <x-slot:action>
                <form method="POST" action="{{ route('databases.store', $application) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary" data-loading="Creating…"><x-icon name="plus" :size="16" /> Create database</button>
                </form>
            </x-slot:action>
        </x-empty>
    </div>
@endif
@endsection
