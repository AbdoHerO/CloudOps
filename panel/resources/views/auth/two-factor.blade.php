@extends('layouts.app')
@section('title', 'Two-factor code')
@section('content')
<div class="card auth-card">
    <span class="grid h-11 w-11 place-items-center rounded-xl bg-brand-soft text-brand"><x-icon name="shield-check" :size="21" /></span>
    <h1 class="mt-4 text-xl font-semibold">Two-factor code</h1>
    <p class="mt-1 text-[13px] soft">Open your authenticator app and type the 6-digit code it shows for CloudOps.</p>
    <form method="POST" action="{{ url('/login/two-factor') }}" class="mt-6 grid gap-4">
        @csrf
        <div class="field">
            <label class="label" for="code">Code</label>
            <input class="input mono text-center text-lg tracking-[0.3em]" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="32">
            <span class="help">Lost your phone? Type one of your recovery codes instead.</span>
        </div>
        @if (($rememberDays ?? 0) > 0)
            <label class="check"><input type="checkbox" name="remember" value="1"> <span>Remember this device for {{ $rememberDays }} days<br><span class="text-[13px] soft">Only on your own computer. Signing out forgets every remembered device.</span></span></label>
        @endif
        <button type="submit" class="btn btn-primary w-full" data-loading="Checking…">Sign in</button>
    </form>
    <p class="mt-5 text-center text-[13px]"><a href="{{ route('login') }}">Start again</a></p>
</div>
@endsection
