@extends('layouts.app')
@section('title', 'Recovery key')
@section('crumbs', 'Settings')
@section('content')
<x-page-head title="Your backup recovery key" :subtitle="$new ? 'Made now. It is shown here so you can keep it: store it before you leave this page.' : 'Shown at your request.'" />

<div class="mx-auto grid max-w-2xl gap-5">
    <x-alert tone="warn" title="Keep it safe, away from this server">
        Every off-server backup is encrypted with this key. If the server is lost, it is the only way to read the backups in R2: CloudOps cannot recover it for you. Store it in a password manager. Anyone who has it and your R2 credentials can read your backups.
    </x-alert>

    <div class="card">
        <div class="card-head"><h2>Recovery key</h2><button type="button" class="btn btn-secondary btn-sm" data-copy-from="#recovery-key"><x-icon name="copy" :size="14" /> Copy</button></div>
        <div class="card-pad">
            <pre id="recovery-key" class="mono overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-surface-2 p-4 text-[13px] text-ink">{{ $identity }}</pre>
            <p class="mt-3 text-xs muted">Public half (safe to share): <span class="mono break-all">{{ $recipient }}</span></p>
        </div>
    </div>

    @if ($new || ! $confirmed)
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
