@extends('layouts.app')
@section('title', 'Sign in')
@section('content')
<div class="card auth-card">
    <h1 class="text-xl font-semibold">Sign in</h1>
    <p class="mt-1 text-[13px] soft">Welcome back. A code from your authenticator app is asked next.</p>
    <form method="POST" action="{{ url('/login') }}" class="mt-6 grid gap-4">
        @csrf
        <div class="field">
            <label class="label" for="email">Email</label>
            <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        </div>
        <div class="field">
            <label class="label" for="password">Password</label>
            <input class="input" id="password" name="password" type="password" required autocomplete="current-password">
        </div>
        <button type="submit" class="btn btn-primary mt-1 w-full" data-loading="Signing in…">Continue <x-icon name="arrow-right" :size="16" /></button>
    </form>
</div>
@endsection
