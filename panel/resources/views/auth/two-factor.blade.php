@extends('layouts.app')
@section('title', 'Two-factor code')
@section('content')
<section class="card narrow">
    <h1>Two-factor code</h1>
    <form method="POST" action="{{ url('/login/two-factor') }}">
        @csrf
        <label for="code">6-digit code, or a recovery code</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="32">
        <button type="submit">Sign in</button>
    </form>
    <p class="muted"><a href="{{ route('login') }}">Start again</a></p>
</section>
@endsection
