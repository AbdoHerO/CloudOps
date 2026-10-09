@extends('layouts.app')
@section('title', 'Recovery key')
@section('crumbs', 'Settings')
@section('content')
@php
    $kept ??= collect();
    $subtitle = match ($mode) {
        'rotation' => 'Made now and shown only this once: store it before you leave this page. It is not in use yet.',
        'first' => 'Made now. It is shown here so you can keep it: store it before you leave this page.',
        default => 'Shown at your request.',
    };
@endphp
<x-page-head :title="$mode === 'rotation' ? 'Your new backup recovery key' : 'Your backup recovery key'" :subtitle="$subtitle" />

<div class="mx-auto grid max-w-2xl gap-5">
    <x-alert tone="warn" title="Keep it safe, away from this server">
        Every off-server backup is encrypted with this key. If the server is lost, it is the only way to read the backups in R2: CloudOps cannot recover it for you. Store it in a password manager. Anyone who has it and your R2 credentials can read your backups.
    </x-alert>

    @if ($mode === 'rotation')
        <x-alert tone="info" title="Nothing changes until you confirm.">
            Copies are still encrypted to the current key. When you confirm, CloudOps proves this new key through your bucket (a test object encrypted to it, read back and decrypted), then new copies use it.
            The copies already in R2{{ $previousCopies !== null ? ' ('.$previousCopies.')' : '' }} are not changed: they keep opening with your current key, which CloudOps keeps, encrypted, until the retention removes them. Keep your copy of the current key until then too.
        </x-alert>
    @endif

    <div class="card">
        <div class="card-head"><h2>{{ $mode === 'rotation' ? 'New recovery key' : 'Recovery key' }}</h2><button type="button" class="btn btn-secondary btn-sm" data-copy-from="#recovery-key"><x-icon name="copy" :size="14" /> Copy</button></div>
        <div class="card-pad">
            <pre id="recovery-key" class="mono overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-surface-2 p-4 text-[13px] text-ink">{{ $identity }}</pre>
            <p class="mt-3 text-xs muted">Public half (safe to share): <span class="mono break-all">{{ $recipient }}</span></p>
        </div>
    </div>

    @if ($mode === 'reveal' && $kept->isNotEmpty())
        <div class="card">
            <div class="card-head"><h2>Previous keys kept</h2></div>
            <div class="card-pad grid gap-3">
                <p class="text-[13px] soft">Copies made before a key was replaced open only with the key they were made with.</p>
                @foreach ($kept as $k)
                    <div>
                        <p class="text-xs muted">{{ \App\Models\BackupKey::fingerprint($k->recipient) }} · {{ $k->origin === 'replaced' ? 'replaced '.($k->retired_at?->toDateString() ?? '') : 'taken back' }}{{ $k->copies !== null ? ' · needed by '.$k->copies.' '.($k->copies === 1 ? 'copy' : 'copies') : '' }}</p>
                        <pre class="mono mt-1 overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-surface-2 p-3 text-[13px] text-ink">{{ $k->identity }}</pre>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if ($mode === 'rotation')
        <form method="POST" action="{{ route('storage.key.activate') }}" class="card card-pad grid gap-3">
            @csrf
            <label class="check"><input type="checkbox" name="saved" value="1" required> <span>I stored the new recovery key somewhere safe, away from this server.</span></label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary w-fit" data-loading="Proving the key…"><x-icon name="shield-check" :size="16" /> Prove it and put it in use</button>
            </div>
        </form>
        <form method="POST" action="{{ route('storage.key.discard') }}" class="-mt-2">
            @csrf
            <button type="submit" class="btn btn-ghost btn-sm">Discard this key: keep using the current one</button>
        </form>
    @elseif ($mode === 'first' || ! $confirmed)
        <form method="POST" action="{{ route('storage.key.confirm') }}" class="card card-pad grid gap-3">
            @csrf
            <label class="check"><input type="checkbox" name="saved" value="1" required> <span>I stored the recovery key somewhere safe, away from this server.</span></label>
            <button type="submit" class="btn btn-primary w-fit"><x-icon name="shield-check" :size="16" /> Done: turn off-server copies on</button>
        </form>
    @else
        <a class="btn btn-secondary w-fit" href="{{ route('storage.show') }}"><x-icon name="arrow-left" :size="16" /> Back to Backup storage</a>
    @endif
</div>
@endsection
