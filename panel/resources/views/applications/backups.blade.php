@extends('layouts.app')
@section('title', $application->label().' backups')
@section('content')
@include('applications._header')

@php
    $sorted = collect($backups ?? [])->sortByDesc('id')->values();
    $latest = $sorted->first();
@endphp

@if (! $destination['off_server'])
    <x-alert tone="warn" class="mb-5" title="Backups are kept on this server only.">They would be lost with the server. Add an off-server destination (S3-compatible storage or SFTP) before relying on them for production.</x-alert>
@endif

<div class="stats">
    <div class="stat">
        <div class="stat-label"><x-icon name="history" :size="15" /> Latest backup</div>
        <div class="stat-value text-[17px]">{{ $latest ? \Illuminate\Support\Carbon::parse((string) $latest['created_at'])->diffForHumans() : 'None yet' }}</div>
        <div class="stat-note">{{ $latest ? substr(str_replace('T', ' ', (string) $latest['created_at']), 0, 16).' UTC' : 'Make the first one now' }}</div>
    </div>
    <div class="stat">
        <div class="stat-label"><x-icon name="calendar-clock" :size="15" /> Schedule</div>
        <div class="stat-value text-[17px]">Every night</div>
        <div class="stat-note">at 03:30, and whenever you click Back up now</div>
    </div>
    <div class="stat">
        <div class="stat-label"><x-icon name="layers" :size="15" /> Kept</div>
        <div class="stat-value text-[17px]">{{ $sorted->count() }} of 7</div>
        <div class="stat-note">older ones are deleted automatically</div>
    </div>
    <div class="stat">
        <div class="stat-label"><x-icon :name="$destination['off_server'] ? 'cloud' : 'hard-drive'" :size="15" /> Stored</div>
        <div class="stat-value text-[17px]">{{ $destination['off_server'] ? 'Off the server' : 'On this server' }}</div>
        <div class="stat-note">{{ $destination['kind'] }}</div>
    </div>
</div>

<div class="section card">
    <div class="card-head">
        <div>
            <h2>Backups</h2>
            <p class="mt-1 text-[13px] soft">Each backup holds the database and the website's settings and uploaded files (<span class="mono">shared/</span>), every part checked by SHA-256. Restoring first saves the current state, and puts it back by itself if the restore fails.</p>
        </div>
        @can('operate', $application)
        <form method="POST" action="{{ route('backups.store', $application) }}">
            @csrf
            <button type="submit" class="btn btn-primary" data-loading="Starting…"><x-icon name="archive" :size="16" /> Back up now</button>
        </form>
        @endcan
    </div>
    @if ($backups === null)
        <x-empty icon="archive" title="Backups could not be listed">The server agent did not answer; try again in a moment.</x-empty>
    @elseif ($sorted->isEmpty())
        <x-empty icon="archive" title="No backup yet">The first nightly backup runs at 03:30. You can also make one right now.</x-empty>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th>Checksum</th><th class="text-right">Restore</th></tr></thead>
                <tbody>
                @foreach ($sorted as $b)
                    <tr>
                        <td>
                            <div class="flex items-center gap-2 font-medium">{{ substr(str_replace('T', ' ', (string) $b['created_at']), 0, 16) }} UTC
                                @if (($b['label'] ?? '') === 'safety')<x-badge tone="info" title="Taken automatically before a restore">Before a restore</x-badge>@endif</div>
                            <div class="mono text-xs muted">{{ $b['id'] }}</div>
                        </td>
                        <td class="soft">{{ $b['database'] ? 'Database and files' : 'Files' }} <span class="text-xs muted">· {{ $b['location'] }}</span></td>
                        <td class="soft">{{ number_format($b['size_bytes'] / 1048576, 1) }} MiB</td>
                        <td><span class="mono text-xs muted" title="{{ $b['sha256'] }}">{{ substr($b['sha256'], 0, 12) }}…</span></td>
                        <td class="text-right">
                            <div class="flex justify-end gap-2">
                                @can('operate', $application)
                                <form method="POST" action="{{ route('backups.restore', $application) }}" data-confirm="The live database and files are replaced by this backup from {{ substr(str_replace('T', ' ', (string) $b['created_at']), 0, 16) }} UTC. A safety backup of the current state is taken first, and put back automatically if the restore fails." data-confirm-title="Restore this backup?" data-confirm-label="Restore over the live data" data-confirm-danger data-confirm-type="{{ $application->slug }}">
                                    @csrf
                                    <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                                    <input type="hidden" name="confirm_restore" value="" data-confirm-field>
                                    <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="rotate-ccw" :size="14" /> Restore</button>
                                </form>
                                @endcan
                                @can('delete', $application)
                                <form method="POST" action="{{ route('backups.destroy', $application) }}" data-confirm="This backup from {{ substr(str_replace('T', ' ', (string) $b['created_at']), 0, 16) }} UTC is deleted for good." data-confirm-title="Delete this backup?" data-confirm-label="Delete" data-confirm-danger data-confirm-type="{{ $application->slug }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                                    <input type="hidden" name="confirm_delete" value="" data-confirm-field>
                                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Delete the backup of {{ $b['id'] }}"><x-icon name="trash-2" :size="14" /></button>
                                </form>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@if ($backupRuns->isNotEmpty())
<div class="section card">
    <div class="card-head"><h2>Recent activity</h2><span class="text-xs muted">backups and restores</span></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>When</th><th>What</th><th>Status</th><th>By</th><th>Result</th></tr></thead>
            <tbody>
            @foreach ($backupRuns as $run)
                <tr>
                    <td class="soft" title="{{ $run->created_at?->format('Y-m-d H:i') }} UTC">{{ $run->created_at?->diffForHumans() }}</td>
                    <td>{{ $run->kind === 'restore' ? 'Restore' : 'Backup' }} @if ($run->backup_id)<span class="mono text-xs muted">{{ $run->backup_id }}</span>@endif</td>
                    <td><x-status :value="$run->status" /></td>
                    <td class="soft">{{ $run->requested_by }}</td>
                    <td class="max-w-[360px] text-[13px] soft">{{ $run->message }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
