@extends('layouts.app')
@section('title', 'New application')
@section('content')
<h1>New application</h1>
@if ($capacity && $capacity['applications']['count'] >= $capacity['applications']['limit'])
    <p class="bad">This server is configured for {{ $capacity['applications']['limit'] }} applications and has {{ $capacity['applications']['count'] }}: the agent refuses another (max_applications).</p>
@endif
<section class="card narrow">
    <form method="POST" action="{{ route('applications.store') }}">
        @csrf
        <label for="name">Name</label>
        <input id="name" name="name" value="{{ old('name') }}" maxlength="80" placeholder="Shop">

        <label for="slug">Slug</label>
        <input id="slug" name="slug" value="{{ old('slug') }}" required pattern="[a-z][a-z0-9-]{1,24}[a-z0-9]" placeholder="shop">
        <p class="muted">Lower-case letters, digits and dashes, 3–26 characters. It names the Linux user (co-shop), the directory, the PHP-FPM pool and the database (co_shop). It cannot be changed.</p>

        <label for="type">Type</label>
        <select id="type" name="type">
            <option value="laravel" @selected(old('type', 'laravel') === 'laravel')>Laravel</option>
            <option value="php" @selected(old('type') === 'php')>Plain PHP</option>
        </select>

        <label for="php_version">PHP</label>
        <select id="php_version" name="php_version"><option value="8.3">8.3</option></select>

        <fieldset>
            <legend>Source</legend>
            <label for="repository_url">Git repository</label>
            <input id="repository_url" name="repository_url" value="{{ old('repository_url') }}" required maxlength="300" placeholder="git@github.com:you/shop.git">
            <p class="muted">SSH (git@github.com:owner/repo.git, with the deploy key shown after creation) or HTTPS for a public repository. Never a URL with a password or token in it.</p>
            <label for="branch">Branch</label>
            <input id="branch" name="branch" value="{{ old('branch', 'main') }}" required maxlength="100">
        </fieldset>

        <fieldset>
            <legend>Domains</legend>
            <label for="primary_domain">Primary domain</label>
            <input id="primary_domain" name="primary_domain" value="{{ old('primary_domain') }}" required maxlength="253" placeholder="shop.example.com">
            <label for="additional_domains">Additional domains</label>
            <input id="additional_domains" name="additional_domains" value="{{ old('additional_domains') }}" placeholder="www.shop.example.com">
            <p class="muted">Separated by spaces or commas; 10 in all. A domain already served on this server (by CloudForge or anything else) is refused. Each needs an A record pointing at this server (Domains page).</p>
        </fieldset>

        <fieldset>
            <legend>Web</legend>
            <label for="document_root">Document root</label>
            <select id="document_root" name="document_root">
                <option value="" @selected(old('document_root', '') === '')>Default (public/ for Laravel, the repository root for PHP)</option>
                <option value="public" @selected(old('document_root') === 'public')>public/</option>
                <option value="." @selected(old('document_root') === '.')>repository root</option>
            </select>
            <label for="health_path">Health check path</label>
            <input id="health_path" name="health_path" value="{{ old('health_path') }}" maxlength="200" placeholder="/up for Laravel, / for PHP">
        </fieldset>

        <fieldset>
            <legend>Database and deployment</legend>
            <label class="check"><input type="checkbox" name="database" value="1" @checked(old('database'))> create a MySQL database (co_&lt;slug&gt;, its own user, written into the .env)</label>
            <label class="check"><input type="checkbox" name="migrate_on_deploy" value="1" @checked(old('migrate_on_deploy'))> webhook deployments run migrations</label>
        </fieldset>

        <fieldset>
            <legend>Laravel processes</legend>
            <label for="workers">Queue workers</label>
            <select id="workers" name="workers">
                @foreach (range(0, 4) as $n)
                    <option value="{{ $n }}" @selected((int) old('workers', 0) === $n)>{{ $n }}</option>
                @endforeach
            </select>
            <label class="check spaced"><input type="checkbox" name="scheduler" value="1" @checked(old('scheduler'))> run the scheduler every minute</label>
            <p class="muted">Both start after the first successful deployment (they need a live release). Ignored for plain PHP.</p>
        </fieldset>

        <fieldset>
            <legend>Environment</legend>
            <label for="environment">Extra .env lines</label>
            <textarea id="environment" name="environment" class="short" spellcheck="false" autocomplete="off" placeholder="MAIL_MAILER=smtp&#10;MAIL_HOST=smtp.example.com">{{ old('environment') }}</textarea>
            <p class="muted">KEY=VALUE, one per line, added to the .env CloudOps writes (APP_NAME, APP_ENV=production, APP_DEBUG=false, APP_URL, and an APP_KEY generated once). APP_KEY cannot be given. Editable later, masked, on the Environment page.</p>
        </fieldset>

        <button type="submit">Create</button>
    </form>
</section>
@endsection
