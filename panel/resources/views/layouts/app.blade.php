<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    @isset($refresh)<meta http-equiv="refresh" content="{{ $refresh }}">@endisset
    <title>@yield('title', 'CloudOps') · CloudOps</title>
    <link rel="stylesheet" href="{{ asset('css/panel.css') }}">
</head>
<body>
@auth
    <header class="bar">
        <a class="brand" href="{{ route('dashboard') }}">CloudOps</a>
        <nav>
            <a href="{{ route('dashboard') }}" @class(['on' => request()->routeIs('dashboard')])>Dashboard</a>
            <a href="{{ route('applications.index') }}" @class(['on' => request()->routeIs('applications.*', 'deployments.*')])>Applications</a>
            <a href="{{ route('https.index') }}" @class(['on' => request()->routeIs('https.*')])>HTTPS</a>
        </nav>
        <form method="POST" action="{{ route('logout') }}" class="logout">
            @csrf
            <button type="submit" class="link">Sign out</button>
        </form>
    </header>
@endauth
<main>
    @if (session('status'))
        <p class="notice">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div class="error">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
