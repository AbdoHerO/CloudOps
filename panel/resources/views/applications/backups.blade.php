@extends('layouts.app')
@section('title', $application->label().' backups')
@section('content')
@include('applications._header')

@php
    $sorted = collect($backups ?? [])->sortByDesc('id')->values();
    $latest = $sorted->first();
    $copies = collect($remote ?? [])->keyBy('id');
    $complete = $copies->where('complete', true);
    $offServer = $storage->canUpload();
    $localIds = $sorted->pluck('id')->all();
@endphp

@if ($offServer)
    <x-alert tone="info" class="mb-5" title="Every backup is also copied off the server.">Encrypted on this server, then stored in your private Cloudflare R2 bucket ({{ $storage->bucket }}): {{ $complete->count() }} {{ $complete->count() === 1 ? 'copy' : 'copies' }} of this website, the newest {{ $storage->retention }} kept.</x-alert>
@elseif (auth()->user()->is_admin)
    <x-alert tone="warn" class="mb-5" title="Backups are kept on this server only.">They would be lost with the server. Connect your Cloudflare R2 bucket in <a href="{{ route('storage.show') }}">Settings → Backup storage</a> to keep an encrypted copy off the server.</x-alert>
@else
    <x-alert tone="warn" class="mb-5" title="Backups are kept on this server only.">They would be lost with the server. The administrator can turn on off-server copies.</x-alert>
@endif
@if ($remoteError)
    <x-alert tone="bad" class="mb-5" title="The off-server copies could not be listed.">{{ $remoteError }}</x-alert>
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
        <div class="stat-label"><x-icon :name="$offServer ? 'cloud' : 'hard-drive'" :size="15" /> Stored</div>
        <div class="stat-value text-[17px]">{{ $offServer ? 'Here and in R2' : 'On this server' }}</div>
        <div class="stat-note">{{ $offServer ? 'encrypted off-server copies' : 'no off-server copy yet' }}</div>
    </div>
</div>

<div class="section card">
    <div class="card-head">
        <div>
            <h2>Backups</h2>
            <p class="mt-1 text-[13px] soft">Each backup holds the database, the website's settings and storage (<span class="mono">.env</span>, <span class="mono">storage/</span>) and, for a website published from uploaded files, those files; every part is checked by SHA-256. A Git website's code comes back from its repository. Restoring first saves the current state, checks the restored website answers, and puts the saved state back by itself if anything fails.</p>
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
                <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th class="hidden md:table-cell">Checksum</th><th>Off-server</th><th class="text-right">Restore</th></tr></thead>
                <tbody>
                @foreach ($sorted as $b)
                    <tr>
                        <td>
                            <div class="flex items-center gap-2 font-medium">{{ substr(str_replace('T', ' ', (string) $b['created_at']), 0, 16) }} UTC
                                @if (($b['label'] ?? '') === 'safety')<x-badge tone="info" title="Taken automatically before a restore">Before a restore</x-badge>@endif</div>
                            <div class="mono text-xs muted">{{ $b['id'] }}</div>
                        </td>
                        <td class="soft">{{ collect([$b['database'] ? 'Database' : null, $b['files'] ? 'settings and storage' : null, ($b['source'] ?? false) ? 'website files' : null])->filter()->implode(', ') }} <span class="text-xs muted">· {{ $b['location'] }}</span></td>
                        <td class="soft">{{ number_format($b['size_bytes'] / 1048576, 1) }} MiB</td>
                        <td class="hidden md:table-cell"><span class="mono text-xs muted" title="{{ $b['sha256'] }}">{{ substr($b['sha256'], 0, 12) }}…</span></td>
                        <td>
                            @if ($complete->has($b['id']))
                                <x-badge tone="ok"><x-icon name="cloud" :size="12" /> In R2</x-badge>
                            @elseif ($offServer)
                                @can('operate', $application)
                                    <form method="POST" action="{{ route('backups.remote.upload', $application) }}" class="inline">
                                        @csrf
                                        <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                                        <button type="submit" class="btn btn-ghost btn-sm" data-loading="Copying…"><x-icon name="cloud-upload" :size="14" /> Copy to R2</button>
                                    </form>
                                @else
                                    <span class="text-xs muted">not copied</span>
                                @endcan
                            @else
                                <span class="text-xs muted">—</span>
                            @endif
                        </td>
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

@if ($remote !== null && $copies->isNotEmpty())
<div class="section card">
    <div class="card-head"><div><h2>Off-server copies</h2><p class="mt-1 text-[13px] soft">In Cloudflare R2, encrypted. Check one (download, decrypt and compare every checksum, changing nothing), or bring it back to this server to restore it.</p></div></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th>Copied</th><th>Opens with</th><th class="text-right"></th></tr></thead>
            <tbody>
            @foreach ($copies->sortByDesc('id') as $c)
                <tr>
                    <td>
                        <div class="font-medium">{{ $c['created_at'] ? substr(str_replace('T', ' ', (string) $c['created_at']), 0, 16).' UTC' : $c['id'] }}
                            @if (! $c['complete'])<x-badge tone="warn">Incomplete upload</x-badge>@endif
                            @if (($c['label'] ?? '') === 'safety')<x-badge tone="info">Before a restore</x-badge>@endif</div>
                        <div class="mono text-xs muted">{{ $c['id'] }}</div>
                    </td>
                    <td class="soft">{{ $c['database'] ? 'Database and files' : 'Files' }}</td>
                    <td class="soft">{{ number_format($c['size_bytes'] / 1048576, 1) }} MiB</td>
                    <td class="soft">{{ $c['uploaded_at'] ? \Illuminate\Support\Carbon::parse((string) $c['uploaded_at'])->diffForHumans() : '—' }}</td>
                    <td>@php([$keyLabel, $keyTone] = $keyLabels[$c['id']] ?? ['—', 'plain'])<x-badge :tone="$keyTone">{{ $keyLabel }}</x-badge></td>
                    <td class="text-right">
                        <div class="flex justify-end gap-2">
                            @if ($c['complete'])
                                @can('operate', $application)
                                    <form method="POST" action="{{ route('backups.remote.verify', $application) }}">
                                        @csrf
                                        <input type="hidden" name="backup_id" value="{{ $c['id'] }}">
                                        <button type="submit" class="btn btn-secondary btn-sm" data-loading="Checking…"><x-icon name="shield-check" :size="14" /> Check</button>
                                    </form>
                                    @unless (in_array($c['id'], $localIds, true))
                                        <form method="POST" action="{{ route('backups.remote.fetch', $application) }}">
                                            @csrf
                                            <input type="hidden" name="backup_id" value="{{ $c['id'] }}">
                                            <button type="submit" class="btn btn-secondary btn-sm" data-loading="Bringing back…"><x-icon name="cloud-download" :size="14" /> Bring back</button>
                                        </form>
                                    @endunless
                                @endcan
                            @endif
                            @can('delete', $application)
                                <form method="POST" action="{{ route('backups.remote.destroy', $application) }}" data-confirm="The copy in R2 of {{ $c['id'] }} is deleted for good. Local backups are not affected." data-confirm-title="Delete this off-server copy?" data-confirm-label="Delete" data-confirm-danger data-confirm-type="{{ $application->slug }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="backup_id" value="{{ $c['id'] }}">
                                    <input type="hidden" name="confirm_delete" value="" data-confirm-field>
                                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Delete the off-server copy of {{ $c['id'] }}"><x-icon name="trash-2" :size="14" /></button>
                                </form>
                            @endcan
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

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
                    <td class="max-w-[360px] text-[13px] soft">{{ $run->message }}@if ($run->remote_status === 'uploaded')<span class="block text-xs text-ok">copied to R2, encrypted</span>@elseif ($run->remote_status === 'failed')<span class="block text-xs text-bad">off-server copy failed: {{ $run->remote_message }}</span>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
