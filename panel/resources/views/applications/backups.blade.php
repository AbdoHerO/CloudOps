@extends('layouts.app')
@section('title', $application->label().' backups')
@section('content')
@include('applications._header')

<section class="card">
    <h2>Backups <form method="POST" action="{{ route('backups.store', $application) }}" class="inline">@csrf<button type="submit" class="small">Back up now</button></form></h2>
    <p class="muted">The database (mysqldump) and <span class="mono">shared/</span> (the .env and storage), every night at 03:30 and on demand, each part checked by SHA-256; the 7 newest are kept.</p>
    @if (! $destination['off_server'])
        <p class="warn"><strong>Backups are kept on this server only</strong> (destination: {{ $destination['kind'] }}). They do not survive the loss of the server: an off-server destination (S3-compatible storage or SFTP) is needed before production use (decision D-23).</p>
    @else
        <p class="good">Copied off the server to {{ $destination['kind'] }}.</p>
    @endif
    @if ($backups !== null && count($backups) === 0)
        <p class="muted">No backup yet.</p>
    @elseif ($backups)
        @php $latest = collect($backups)->sortByDesc('id')->first(); @endphp
        <p>Latest backup: <span class="mono">{{ $latest['id'] }}</span> ({{ substr((string) $latest['created_at'], 0, 16) }} UTC, {{ number_format($latest['size_bytes'] / 1048576, 1) }} MiB).
            <span class="muted">Retention: the 7 newest are kept; older ones are deleted automatically after each backup.</span></p>
        <table>
            <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th>SHA-256</th><th>Restore</th></tr></thead>
            <tbody>
            @foreach ($backups as $b)
                <tr>
                    <td class="mono">{{ $b['id'] }}</td>
                    <td>{{ $b['database'] ? 'database, ' : '' }}files · {{ $b['location'] }}</td>
                    <td>{{ number_format($b['size_bytes'] / 1048576, 1) }} MiB</td>
                    <td class="mono muted">{{ substr($b['sha256'], 0, 12) }}…</td>
                    <td>
                        <form method="POST" action="{{ route('backups.restore', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                            <input name="confirm_restore" placeholder="type {{ $application->slug }}" autocomplete="off" required aria-label="confirm restore">
                            <button type="submit" class="small danger">Restore over the live data</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</section>

@if ($backupRuns->isNotEmpty())
<section class="card">
    <h2>Recent backup and restore runs</h2>
    <table>
        <thead><tr><th>Requested</th><th>By</th><th>Kind</th><th>Status</th><th>Result</th></tr></thead>
        <tbody>
        @foreach ($backupRuns as $run)
            <tr>
                <td class="muted">{{ $run->created_at?->format('Y-m-d H:i') }}</td>
                <td class="muted">{{ $run->requested_by }}</td>
                <td>{{ $run->kind }} @if ($run->backup_id)<span class="mono">{{ $run->backup_id }}</span>@endif</td>
                <td><span @class(['pill', 'good' => $run->status === 'successful', 'bad' => $run->status === 'failed', 'wait' => in_array($run->status, ['pending', 'running'], true)])>{{ $run->status }}</span></td>
                <td class="muted">{{ $run->message }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endif
@endsection
