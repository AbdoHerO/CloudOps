@extends('layouts.app')
@section('title', 'Set up your account')
@section('content')
<div class="card auth-card">
    <div class="text-xs font-medium uppercase tracking-wide text-brand">{{ ($twoFactor ?? true) ? 'Step 1 of 2' : 'Owner account' }}</div>
    <h1 class="mt-1 text-xl font-semibold">Set up your account</h1>
    @if ($direct)
        <p class="mt-1 text-[13px] soft">This is the first visit to your panel. Type the owner's email and the setup code issued on the server, then choose a password. This page disappears once the account exists.</p>
    @else
        <p class="mt-1 text-[13px] soft">This is the first visit to your panel. Create the owner account for <strong class="text-ink">{{ $email }}</strong>, the address Cloudflare just verified. This page disappears once the account exists.</p>
    @endif
    <form method="POST" action="{{ route('setup.store') }}" class="mt-6 grid gap-4">
        @csrf
        @if ($direct)
            <div class="field">
                <label class="label" for="email">Owner email</label>
                <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="255" autocomplete="email" autofocus>
            </div>
            <div class="field">
                <label class="label" for="setup_code">Setup code</label>
                <input class="input mono tracking-wider" id="setup_code" name="setup_code" required maxlength="64" autocomplete="off" spellcheck="false" placeholder="XXXXX-XXXXX-XXXXX-XXXXX">
                <span class="help">Issued on the server with <span class="mono">php artisan cloudops:setup-code</span>. It works once, for 24 hours.</span>
            </div>
        @endif
        <div class="field">
            <label class="label" for="name">Your name</label>
            <input class="input" id="name" name="name" value="{{ old('name', 'Owner') }}" required maxlength="80" autocomplete="name">
        </div>
        <div class="field">
            <label class="label" for="password">Password</label>
            <input class="input" id="password" name="password" type="password" required minlength="16" maxlength="1024" autocomplete="new-password" @unless ($direct) autofocus @endunless>
            <span class="help">At least 16 characters. A password manager can generate one.</span>
        </div>
        <div class="field">
            <label class="label" for="password_confirmation">Password again</label>
            <input class="input" id="password_confirmation" name="password_confirmation" type="password" required minlength="16" maxlength="1024" autocomplete="new-password">
        </div>
        @if ($twoFactor ?? true)
            <button type="submit" class="btn btn-primary w-full" data-loading="Saving…">Continue <x-icon name="arrow-right" :size="16" /></button>
        @else
            <button type="submit" class="btn btn-primary w-full" data-loading="Saving…">Create my account</button>
        @endif
    </form>
    @if ($twoFactor ?? true)
        <p class="mt-5 text-[13px] soft">Next you link an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 1Password…). Signing in always needs the password and a code from that app.</p>
    @else
        <p class="mt-5 text-[13px] soft">On this server, signing in needs only this password: choose a long one, used nowhere else (a password manager can generate and keep it).</p>
    @endif
</div>
@endsection
