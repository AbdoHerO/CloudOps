@extends('layouts.app')
@section('title', 'Set up your account')
@section('content')
<section class="card narrow">
    <h1>Set up your account</h1>
    <p>This is the first visit to your CloudOps panel. Create the owner account for <strong>{{ $email }}</strong> (the address Cloudflare just verified). This page disappears once the account exists.</p>
    <form method="POST" action="{{ route('setup.store') }}">
        @csrf
        <label for="name">Your name</label>
        <input id="name" name="name" value="{{ old('name', 'Owner') }}" required maxlength="80" autocomplete="name">
        <label for="password">Password (at least 16 characters)</label>
        <input id="password" name="password" type="password" required minlength="16" maxlength="1024" autocomplete="new-password" autofocus>
        <label for="password_confirmation">Password again</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required minlength="16" maxlength="1024" autocomplete="new-password">
        <button type="submit">Continue</button>
    </form>
    <p class="muted">Next: you link an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 1Password...). Signing in will always need the password and a code from that app.</p>
</section>
@endsection
