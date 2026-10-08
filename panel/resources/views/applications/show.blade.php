@extends('layouts.app')
@section('title', $application->slug)
@section('content')
<h1>{{ $application->slug }} <span class="muted">{{ $application->type }} · PHP {{ $application->php_version }}</span></h1>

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
    <p>Removes the Linux user, the files, the PHP-FPM pool and the Nginx site of this application. It cannot be undone.</p>
    <form method="POST" action="{{ route('applications.destroy', $application) }}" class="inline">
        @csrf
        @method('DELETE')
        <label for="confirm">Type <span class="mono">{{ $application->slug }}</span> to confirm</label>
        <input id="confirm" name="confirm" required autocomplete="off">
        <button type="submit" class="danger">Delete application</button>
    </form>
</section>
@endsection
