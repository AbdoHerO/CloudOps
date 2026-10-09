@extends('layouts.app')
@section('title', 'Set up your account')
@section('content')
<div class="card auth-card">
    <div class="text-xs font-medium uppercase tracking-wide text-brand">Step 1 of 2</div>
    <h1 class="mt-1 text-xl font-semibold">Set up your account</h1>
    <p class="mt-1 text-[13px] soft">This is the first visit to your panel. Create the owner account for <strong class="text-ink">{{ $email }}</strong>, the address Cloudflare just verified. This page disappears once the account exists.</p>
    <form method="POST" action="{{ route('setup.store') }}" class="mt-6 grid gap-4">
        @csrf
        <div class="field">
            <label class="label" for="name">Your name</label>
            <input class="input" id="name" name="name" value="{{ old('name', 'Owner') }}" required maxlength="80" autocomplete="name">
        </div>
        <div class="field">
            <label class="label" for="password">Password</label>
            <input class="input" id="password" name="password" type="password" required minlength="16" maxlength="1024" autocomplete="new-password" autofocus>
            <span class="help">At least 16 characters. A password manager can generate one.</span>
        </div>
        <div class="field">
            <label class="label" for="password_confirmation">Password again</label>
            <input class="input" id="password_confirmation" name="password_confirmation" type="password" required minlength="16" maxlength="1024" autocomplete="new-password">
        </div>
        <button type="submit" class="btn btn-primary w-full" data-loading="Saving…">Continue <x-icon name="arrow-right" :size="16" /></button>
    </form>
    <p class="mt-5 text-[13px] soft">Next you link an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 1Password…). Signing in always needs the password and a code from that app.</p>
</div>
@endsection
