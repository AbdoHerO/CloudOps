@extends('layouts.app')
@section('title', 'Sign in')
@section('content')
<div class="card auth-card">
    <h1 class="text-xl font-semibold">Sign in</h1>
    <p class="mt-1 text-[13px] soft">Welcome back.@if ($twoFactor ?? true) A code from your authenticator app is asked next.@endif</p>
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
        @if (! ($twoFactor ?? true) && ($rememberDays ?? 0) > 0)
            <label class="check"><input type="checkbox" name="remember" value="1"> <span>Remember this device for {{ $rememberDays }} days<br><span class="text-[13px] soft">Only on your own computer. Signing out forgets every remembered device.</span></span></label>
        @endif
        <button type="submit" class="btn btn-primary mt-1 w-full" data-loading="Signing in…">@if ($twoFactor ?? true) Continue <x-icon name="arrow-right" :size="16" />@else Sign in @endif</button>
    </form>
</div>
@endsection
