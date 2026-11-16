@extends('layouts.app')
@section('title', 'Accept your invitation')
@section('content')
<div class="card auth-card">
    <div class="text-xs font-medium uppercase tracking-wide text-brand">{{ ($twoFactor ?? true) ? 'Step 1 of 2' : 'Your account' }}</div>
    <h1 class="mt-1 text-xl font-semibold">Accept your invitation</h1>
    <p class="mt-1 text-[13px] soft">You were invited to manage websites in this CloudOps panel. Choose your name and a password{{ ($twoFactor ?? true) ? '; next you link an authenticator app' : '' }}.</p>
    <form method="POST" action="{{ route('invitation.store') }}" class="mt-6 grid gap-4" autocomplete="off">
        @csrf
        <div class="field">
            <label class="label" for="code">Invitation code</label>
            <input class="input mono" id="code" name="code" required maxlength="64" spellcheck="false" data-invitation-code placeholder="Filled in from your invitation link">
            <span class="help">Opening the link fills this in. Otherwise paste the part of the link after #.</span>
        </div>
        <div class="field">
            <label class="label" for="name">Your name</label>
            <input class="input" id="name" name="name" value="{{ old('name') }}" required maxlength="80" autocomplete="name">
        </div>
        <div class="field">
            <label class="label" for="password">Password</label>
            <input class="input" id="password" name="password" type="password" required minlength="16" maxlength="1024" autocomplete="new-password">
            <span class="help">At least 16 characters. A password manager can generate one.</span>
        </div>
        <div class="field">
            <label class="label" for="password_confirmation">Password again</label>
            <input class="input" id="password_confirmation" name="password_confirmation" type="password" required minlength="16" maxlength="1024" autocomplete="new-password">
        </div>
        <button type="submit" class="btn btn-primary w-full" data-loading="Checking…">Continue <x-icon name="arrow-right" :size="16" /></button>
    </form>
    <p class="mt-5 text-[13px] soft">The invitation works once, until it expires. {{ ($twoFactor ?? true) ? 'Signing in always needs the password and a code from your authenticator app.' : 'On this server, signing in needs only this password: choose a long one, used nowhere else.' }}</p>
</div>
@endsection
