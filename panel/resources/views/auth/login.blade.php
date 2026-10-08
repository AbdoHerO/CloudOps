@extends('layouts.app')
@section('title', 'Sign in')
@section('content')
<section class="card narrow">
    <h1>Sign in</h1>
    <form method="POST" action="{{ url('/login') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button type="submit">Continue</button>
    </form>
    <p class="muted">A code from your authenticator app is asked next.</p>
</section>
@endsection
