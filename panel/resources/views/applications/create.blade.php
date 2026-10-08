@extends('layouts.app')
@section('title', 'New application')
@section('content')
<h1>New application</h1>
<section class="card narrow">
    <form method="POST" action="{{ route('applications.store') }}">
        @csrf
        <label for="slug">Name (slug)</label>
        <input id="slug" name="slug" value="{{ old('slug') }}" required pattern="[a-z][a-z0-9-]{1,24}[a-z0-9]" placeholder="shop">
        <p class="muted">Lower-case letters, digits and dashes, 3–26 characters. It names the Linux user (co-shop), the directory and the PHP-FPM pool.</p>

        <label for="type">Type</label>
        <select id="type" name="type">
            <option value="laravel" @selected(old('type', 'laravel') === 'laravel')>Laravel</option>
            <option value="php" @selected(old('type') === 'php')>Plain PHP</option>
        </select>

        <label for="php_version">PHP</label>
        <select id="php_version" name="php_version"><option value="8.3">8.3</option></select>

        <label for="hostnames">Hostnames</label>
        <input id="hostnames" name="hostnames" value="{{ old('hostnames') }}" required placeholder="shop.example.com www.shop.example.com">
        <p class="muted">The first is the primary. A hostname already served on this server (by CloudForge or anything else) is refused.</p>

        <label for="repository_url">Git repository</label>
        <input id="repository_url" name="repository_url" value="{{ old('repository_url') }}" required placeholder="git@github.com:you/shop.git">

        <label for="branch">Branch</label>
        <input id="branch" name="branch" value="{{ old('branch', 'main') }}" required>

        <button type="submit">Create</button>
    </form>
</section>
@endsection
