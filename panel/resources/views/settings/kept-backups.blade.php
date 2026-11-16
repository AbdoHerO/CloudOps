@extends('layouts.app')
@section('title', 'Kept backups')
@section('crumbs', 'Settings')
@section('content')
@php
    $size = fn (int $b): string => $b >= 1048576 ? sprintf('%.1f MiB', $b / 1048576) : sprintf('%.0f KiB', max(1, $b / 1024));
    $when = fn (?string $t): string => $t ? substr(str_replace('T', ' ', $t), 0, 16).' UTC' : '—';
@endphp
<x-page-head title="Settings" subtitle="Server-wide settings, for administrators." />

<nav class="segmented mb-4" aria-label="Settings">
    <a href="{{ route('storage.show') }}"><x-icon name="cloud" :size="14" /> Backup storage</a>
    <a href="{{ route('kept.index') }}" aria-current="page"><x-icon name="archive" :size="14" /> Kept backups</a>
    <a href="{{ route('mcp.index') }}"><x-icon name="sparkles" :size="14" /> MCP access</a>
</nav>

<x-alert tone="info" class="mb-5" title="Backups of websites that no longer exist.">
    When a website is deleted with its backups kept, they stay here (a final backup is taken first). No website page shows them. To bring a website back, create it again with the same identifier and tick "Reuse the kept backups": they then appear on its Backups page, ready to restore. Otherwise delete them here.
</x-alert>

<div class="grid gap-5">
    <section class="card">
        <div class="card-head"><div><h2>On this server</h2><p class="mt-1 text-[13px] soft">In /var/lib/cloudops/backups, readable only by the agent.</p></div></div>
        @if ($localError)
            <div class="card-pad"><x-alert tone="bad" title="They could not be listed.">{{ $localError }}</x-alert></div>
        @elseif (empty($local))
            <div class="card-pad text-[13px] muted">No kept backup: every backup on this server belongs to a website.</div>
        @else
            <div class="card-pad grid gap-4">
                @foreach ($local as $w)
                    <div class="rounded-lg border border-line">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                            <div><span class="mono font-medium text-ink">{{ $w['slug'] }}</span> <span class="text-xs muted">{{ count($w['backups']) }} {{ count($w['backups']) === 1 ? 'backup' : 'backups' }}, {{ $size((int) $w['size_bytes']) }}</span></div>
                            <form method="POST" action="{{ route('kept.local.destroy') }}" data-confirm="Every kept backup of {{ $w['slug'] }} on this server is deleted for good." data-confirm-title="Delete all kept backups of {{ $w['slug'] }}?" data-confirm-label="Delete all" data-confirm-danger data-confirm-type="{{ $w['slug'] }}">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="slug" value="{{ $w['slug'] }}">
                                <input type="hidden" name="confirm" value="" data-confirm-field>
                                <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="trash-2" :size="14" /> Delete all</button>
                            </form>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th>Backup</th><th>Contents</th><th>Size</th><th class="w-10"></th></tr></thead>
                                <tbody>
                                @foreach ($w['backups'] as $b)
                                    <tr>
                                        <td><div class="font-medium">{{ $when($b['created_at'] ?? null) }} @if (($b['label'] ?? '') === 'safety')<x-badge tone="info">Before a restore</x-badge>@endif</div><div class="mono text-xs muted">{{ $b['id'] }}</div></td>
                                        <td class="soft">{{ collect([$b['database'] ? 'database' : null, $b['files'] ? 'settings and storage' : null, ($b['source'] ?? false) ? 'website files' : null])->filter()->implode(', ') }}</td>
                                        <td class="soft">{{ $size((int) $b['size_bytes']) }}</td>
                                        <td>
                                            <form method="POST" action="{{ route('kept.local.destroy') }}" data-confirm="The kept backup {{ $b['id'] }} of {{ $w['slug'] }} is deleted for good." data-confirm-title="Delete this kept backup?" data-confirm-label="Delete" data-confirm-danger data-confirm-type="{{ $w['slug'] }}">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="slug" value="{{ $w['slug'] }}">
                                                <input type="hidden" name="backup_id" value="{{ $b['id'] }}">
                                                <input type="hidden" name="confirm" value="" data-confirm-field>
                                                <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Delete the kept backup {{ $b['id'] }}"><x-icon name="trash-2" :size="14" /></button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="card">
        <div class="card-head"><div><h2>In R2</h2><p class="mt-1 text-[13px] soft">Off-server copies, under {{ $storage->prefix ?? 'the folder' }}, of websites that no longer exist here.</p></div></div>
        @if (! $storage->isConfigured() || $storage->connected_at === null)
            <div class="card-pad text-[13px] muted">Off-server storage is not connected.</div>
        @elseif ($remoteError)
            <div class="card-pad"><x-alert tone="bad" title="They could not be listed.">{{ $remoteError }}</x-alert></div>
        @elseif (empty($remote))
            <div class="card-pad text-[13px] muted">No copy of a former website in R2.</div>
        @else
            <div class="card-pad grid gap-4">
                @foreach ($remote as $slug => $copies)
                    <div class="rounded-lg border border-line">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                            <div><span class="mono font-medium text-ink">{{ $slug }}</span> <span class="text-xs muted">{{ count($copies) }} {{ count($copies) === 1 ? 'copy' : 'copies' }}</span></div>
                            <form method="POST" action="{{ route('kept.remote.destroy') }}" data-confirm="Every copy of {{ $slug }} in R2 is deleted for good, by exact name." data-confirm-title="Delete all copies of {{ $slug }} in R2?" data-confirm-label="Delete all" data-confirm-danger data-confirm-type="{{ $slug }}">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="slug" value="{{ $slug }}">
                                <input type="hidden" name="confirm" value="" data-confirm-field>
                                <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="trash-2" :size="14" /> Delete all</button>
                            </form>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th>Copy</th><th>Size</th><th>Opens with</th><th class="text-right"></th></tr></thead>
                                <tbody>
                                @foreach ($copies as $c)
                                    @php [$keyLabel, $keyTone] = $storage->keyLabel(isset($c['recipient']) ? (string) $c['recipient'] : null); @endphp
                                    <tr>
                                        <td><div class="font-medium">{{ $when($c['created_at'] ?? null) }} @if (! $c['complete'])<x-badge tone="warn">Incomplete upload</x-badge>@endif</div><div class="mono text-xs muted">{{ $c['id'] }}</div></td>
                                        <td class="soft">{{ $size((int) $c['size_bytes']) }}</td>
                                        <td><x-badge :tone="$keyTone">{{ $keyLabel }}</x-badge></td>
                                        <td class="text-right">
                                            <div class="flex justify-end gap-2">
                                                @if ($c['complete'])
                                                    <form method="POST" action="{{ route('kept.remote.verify') }}">
                                                        @csrf
                                                        <input type="hidden" name="slug" value="{{ $slug }}">
                                                        <input type="hidden" name="backup_id" value="{{ $c['id'] }}">
                                                        <button type="submit" class="btn btn-secondary btn-sm" data-loading="Checking…"><x-icon name="shield-check" :size="14" /> Check</button>
                                                    </form>
                                                @endif
                                                <form method="POST" action="{{ route('kept.remote.destroy') }}" data-confirm="The copy {{ $c['id'] }} of {{ $slug }} in R2 is deleted for good." data-confirm-title="Delete this copy?" data-confirm-label="Delete" data-confirm-danger data-confirm-type="{{ $slug }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <input type="hidden" name="slug" value="{{ $slug }}">
                                                    <input type="hidden" name="backup_id" value="{{ $c['id'] }}">
                                                    <input type="hidden" name="confirm" value="" data-confirm-field>
                                                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Delete the copy {{ $c['id'] }}"><x-icon name="trash-2" :size="14" /></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
</div>
@endsection
