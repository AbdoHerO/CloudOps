@extends('layouts.app')
@section('title', $application->slug)
@section('content')
<h1>{{ $application->slug }} <span class="muted">{{ $application->type }} · PHP {{ $application->php_version }}</span>
    @if ($health)<span @class(['pill', 'good' => $health->healthy, 'bad' => ! $health->healthy])>{{ $health->healthy ? 'healthy' : 'unhealthy' }}</span>@endif
    <a class="button small secondary" href="{{ route('logs.show', $application) }}">Logs</a></h1>
@if ($health && ! $health->healthy)
    <p class="bad">Last check {{ $health->checked_at->diffForHumans() }}: {{ $health->detail }}</p>
@endif

@if ($agentError)
    <p class="bad">The agent did not answer: {{ $agentError }}</p>
@endif

<section class="card">
    <h2>Deploy</h2>
    <p>
        Branch <span class="mono">{{ $application->repository_branch }}</span> of <span class="mono">{{ $application->repository_url }}</span>.
        Live release: <span class="mono">{{ $releases['current_release'] ?? $application->current_release ?? 'none' }}</span>.
    </p>
    <form method="POST" action="{{ route('deployments.store', $application) }}" class="inline">
        @csrf
        <label class="check"><input type="checkbox" name="migrate" value="1"> run migrations (<span class="mono">migrate --force</span>)</label>
        <label class="check"><input type="checkbox" name="skip_assets" value="1"> skip the npm build</label>
        <button type="submit">Deploy now</button>
    </form>
</section>

<section class="card">
    <h2>Deployments</h2>
    @include('deployments._table', ['deployments' => $deployments])
</section>

@if ($releases && count($releases['releases']) > 0)
<section class="card">
    <h2>Retained releases</h2>
    <p class="muted">Reverting points the site back at a release that is already built; nothing is rebuilt.</p>
    <table>
        <tbody>
        @foreach (array_reverse($releases['releases']) as $release)
            <tr>
                <td class="mono">{{ $release }}</td>
                <td>
                    @if ($release === $releases['current_release'])
                        <span class="pill good">live</span>
                    @else
                        <form method="POST" action="{{ route('deployments.revert', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="release" value="{{ $release }}">
                            <button type="submit" class="small secondary">Revert to this release</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endif

<section class="card">
    <h2>Database</h2>
    @if ($database && $database['exists'])
        <p>
            MySQL database <span class="mono">{{ $database['database'] }}</span>, user <span class="mono">{{ $database['user'] }}</span>:
            {{ $database['tables'] }} table(s), {{ number_format($database['size_bytes'] / 1048576, 1) }} MiB.
            The credentials are in the application's <span class="mono">.env</span> only; the panel never sees the password.
        </p>
        <form method="POST" action="{{ route('databases.rotate', $application) }}" class="inline">
            @csrf
            <button type="submit" class="small secondary">Generate a new password</button>
        </form>
        <form method="POST" action="{{ route('databases.destroy', $application) }}" class="inline">
            @csrf
            @method('DELETE')
            <label for="confirm_database">Type <span class="mono">{{ $application->slug }}</span> to drop the database and all its data</label>
            <input id="confirm_database" name="confirm_database" required autocomplete="off">
            <button type="submit" class="small danger">Drop database</button>
        </form>
    @elseif ($database)
        <p class="muted">No database. Creating one adds <span class="mono">{{ $database['database'] }}</span> and a MySQL user with access to it only, and writes the DB_ settings into the application's <span class="mono">.env</span>.</p>
        <form method="POST" action="{{ route('databases.store', $application) }}" class="inline">
            @csrf
            <button type="submit">Create database</button>
        </form>
    @endif
</section>

@if ($application->type === 'laravel')
<section class="card">
    <h2>Queue workers and scheduler</h2>
    <p class="muted">Workers run <span class="mono">artisan queue:work</span> as <span class="mono">co-{{ $application->slug }}</span> from the live release (systemd, restarted after every deployment; each finishes its current job first). The scheduler runs <span class="mono">artisan schedule:run</span> every minute.</p>
    @if ($workers && count($workers['workers']) > 0)
        <table>
            <tbody>
            @foreach ($workers['workers'] as $w)
                <tr><td class="mono">{{ $w['unit'] }}</td><td><span @class(['pill', 'good' => $w['active'] === 'active', 'bad' => $w['active'] !== 'active'])>{{ $w['active'] }}</span></td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    <form method="POST" action="{{ route('workers.apply', $application) }}" class="inline">
        @csrf
        <label for="count">Workers</label>
        <select id="count" name="count">
            @foreach (range(0, 4) as $n)
                <option value="{{ $n }}" @selected(count($workers['workers'] ?? []) === $n)>{{ $n }}</option>
            @endforeach
        </select>
        <label for="queues">Queues</label>
        <input id="queues" name="queues" placeholder="default" maxlength="200">
        <button type="submit" class="small">Apply</button>
    </form>
    @if ($workers && count($workers['workers']) > 0)
        <form method="POST" action="{{ route('workers.restart', $application) }}" class="inline">
            @csrf
            <button type="submit" class="small secondary">Restart workers</button>
        </form>
    @endif
    <form method="POST" action="{{ route('workers.scheduler', $application) }}" class="inline">
        @csrf
        <input type="hidden" name="enabled" value="{{ ($workers['scheduler'] ?? false) ? '0' : '1' }}">
        <span>Scheduler: <strong>{{ ($workers['scheduler'] ?? false) ? 'on' : 'off' }}</strong></span>
        <button type="submit" class="small secondary">{{ ($workers['scheduler'] ?? false) ? 'Turn off' : 'Turn on' }}</button>
    </form>
</section>
@endif

<section class="card">
    <h2>HTTPS</h2>
    <p class="muted">A Cloudflare Origin CA certificate for a hostname proxied through Cloudflare (orange cloud, zone on Full (strict)). The key is made on this server; CloudOps uses its own narrow Cloudflare token. Port 443 is opened through CloudForge.</p>
    <table>
        <tbody>
        @foreach ($application->hostnames as $h)
            <tr>
                <td class="mono">{{ $h->hostname }}</td>
                @if (isset($tls[$h->hostname]))
                    <td><span class="pill good">HTTPS</span> <span class="muted">{{ $tls[$h->hostname]['method'] }}, until {{ substr((string) $tls[$h->hostname]['not_after'], 0, 10) }}</span></td>
                    <td></td>
                @else
                    <td><span class="pill">HTTP only</span></td>
                    <td>
                        <form method="POST" action="{{ route('certificates.store', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="hostname" value="{{ $h->hostname }}">
                            <button type="submit" class="small secondary">Issue an Origin CA certificate</button>
                        </form>
                    </td>
                @endif
            </tr>
        @endforeach
        </tbody>
    </table>
</section>

<section class="card">
    <h2>Backups <form method="POST" action="{{ route('backups.store', $application) }}" class="inline">@csrf<button type="submit" class="small">Back up now</button></form></h2>
    <p class="muted">Database and <span class="mono">shared/</span> (the .env and storage), every night at 03:30 and on demand; the 7 newest are kept. <strong>They are kept on this server only</strong>: an off-server copy needs a destination (decision D-23).</p>
    @if ($backupRuns->isNotEmpty())
        <table>
            <thead><tr><th>Requested</th><th>Kind</th><th>Status</th><th>Result</th></tr></thead>
            <tbody>
            @foreach ($backupRuns as $run)
                <tr>
                    <td class="muted">{{ $run->created_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ $run->kind }} @if ($run->backup_id)<span class="mono">{{ $run->backup_id }}</span>@endif</td>
                    <td><span @class(['pill', 'good' => $run->status === 'successful', 'bad' => $run->status === 'failed', 'wait' => in_array($run->status, ['pending', 'running'], true)])>{{ $run->status }}</span></td>
                    <td class="muted">{{ $run->message }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if ($backups && count($backups) > 0)
        <table>
            <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th>Restore</th></tr></thead>
            <tbody>
            @foreach ($backups as $b)
                <tr>
                    <td class="mono">{{ $b['id'] }}</td>
                    <td>{{ $b['database'] ? 'database, ' : '' }}files · {{ $b['location'] }}</td>
                    <td>{{ number_format($b['size_bytes'] / 1048576, 1) }} MiB</td>
                    <td>
                        <form method="POST" action="{{ route('backups.restore', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                            <input name="confirm_restore" placeholder="type {{ $application->slug }}" autocomplete="off" required>
                            <button type="submit" class="small danger">Restore over the live data</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</section>

<section class="card">
    <h2>Details</h2>
    <dl>
        <dt>Hostnames</dt><dd>{{ $application->hostnames->pluck('hostname')->implode(', ') }}</dd>
        <dt>Linux user</dt><dd class="mono">co-{{ $application->slug }}</dd>
        <dt>Health check</dt><dd class="mono">{{ $application->health_path }}</dd>
        <dt>Deploy key</dt><dd>
            @if ($deployKey)
                <pre class="wrap">{{ $deployKey['public_key'] }}</pre>
                <span class="muted">{{ $deployKey['fingerprint'] }} — add it to the repository as a <strong>read-only</strong> deploy key.</span>
            @else — @endif
        </dd>
        <dt>Push webhook</dt><dd>
            <span class="mono">{{ $webhookBase }}/hooks/github/{{ $application->slug }}</span> (GitHub) ·
            <span class="mono">{{ $webhookBase }}/hooks/gitlab/{{ $application->slug }}</span> (GitLab)<br>
            <span class="muted">The secret is shown on the server only: <span class="mono">php artisan cloudops:app:webhook {{ $application->slug }}</span>.
            Webhook deployments run migrations: {{ $application->migrate_on_deploy ? 'yes' : 'no' }}.</span>
        </dd>
    </dl>
</section>

<section class="card danger">
    <h2>Delete</h2>
    <p>Removes the Linux user, the files, the PHP-FPM pool and the Nginx site of this application. It cannot be undone.
    @if ($database && $database['exists']) Drop its database first. @endif</p>
    <form method="POST" action="{{ route('applications.destroy', $application) }}" class="inline">
        @csrf
        @method('DELETE')
        <label for="confirm">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
        <input id="confirm" name="confirm" required autocomplete="off">
        <button type="submit" class="danger">Delete application</button>
    </form>
</section>
@endsection
