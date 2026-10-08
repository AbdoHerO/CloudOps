@extends('layouts.app')
@section('title', 'Link your authenticator app')
@section('content')
<section class="card narrow">
    <h1>Link your authenticator app</h1>
    <ol>
        <li>Open your authenticator app on your phone and choose <strong>add an account</strong> / <strong>scan a QR code</strong>.</li>
        <li>Scan this code:</li>
    </ol>
    <div class="qr">{{ $qr }}</div>
    <p class="muted">Cannot scan? Choose "enter a setup key" in the app and type: <span class="mono">{{ $secret }}</span> (account {{ $email }}, time-based).</p>
    <form method="POST" action="{{ route('setup.two-factor.confirm') }}">
        @csrf
        <label for="code">3. Type the 6-digit code the app now shows</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="16">
        <button type="submit">Create my account</button>
    </form>
    <p class="muted"><a href="{{ route('setup') }}">Start again</a></p>
</section>
@endsection
