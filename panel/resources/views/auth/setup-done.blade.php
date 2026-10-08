@extends('layouts.app')
@section('title', 'Account created')
@section('content')
<section class="card narrow">
    <h1>Your account is ready</h1>
    <p>Keep these <strong>recovery codes</strong> somewhere safe (a password manager, or printed). Each one replaces an authenticator code once, if you lose your phone. They are shown only now.</p>
    <pre class="wrap">@foreach ($codes as $code){{ $code }}
@endforeach</pre>
    <a class="button" href="{{ route('dashboard') }}">I saved them: open the panel</a>
</section>
@endsection
