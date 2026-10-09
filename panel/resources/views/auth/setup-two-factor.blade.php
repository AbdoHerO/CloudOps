@extends('layouts.app')
@section('title', 'Link your authenticator app')
@section('content')
<div class="card auth-card">
    <div class="text-xs font-medium uppercase tracking-wide text-brand">Step 2 of 2</div>
    <h1 class="mt-1 text-xl font-semibold">Link your authenticator app</h1>
    <ol class="mt-4 grid gap-2 text-[13px] soft">
        <li class="flex gap-2.5"><span class="grid h-5 w-5 flex-none place-items-center rounded-full bg-surface-3 text-[11px] font-semibold text-ink">1</span><span>In your authenticator app, choose <strong class="text-ink">add an account</strong> then <strong class="text-ink">scan a QR code</strong>.</span></li>
        <li class="flex gap-2.5"><span class="grid h-5 w-5 flex-none place-items-center rounded-full bg-surface-3 text-[11px] font-semibold text-ink">2</span><span>Scan this code:</span></li>
    </ol>
    <div class="qr mt-4 flex justify-center">{{ $qr }}</div>
    <details class="mt-3 text-[13px] soft">
        <summary class="cursor-pointer text-center">Cannot scan?</summary>
        <p class="mt-2">Choose "enter a setup key" in the app and type this key (account {{ $email }}, time-based):</p>
        <div class="mt-2 flex items-center gap-2">
            <code class="code-block mono flex-1 text-center" id="totp-secret">{{ $secret }}</code>
            <button type="button" class="btn btn-secondary btn-icon" data-copy-from="#totp-secret" aria-label="Copy the key"><x-icon name="copy" :size="15" /></button>
        </div>
    </details>
    <form method="POST" action="{{ $action ?? route('setup.two-factor.confirm') }}" class="mt-5 grid gap-4">
        @csrf
        <div class="field">
            <label class="label" for="code">3. Type the 6-digit code the app now shows</label>
            <input class="input mono text-center text-lg tracking-[0.3em]" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="16">
        </div>
        <button type="submit" class="btn btn-primary w-full" data-loading="Creating…">Create my account</button>
    </form>
    <p class="mt-5 text-center text-[13px]"><a href="{{ $restart ?? route('setup') }}">Start again</a></p>
</div>
@endsection
