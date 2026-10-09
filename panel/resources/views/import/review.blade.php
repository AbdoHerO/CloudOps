@extends('layouts.app')
@section('title', 'Review the website')
@section('crumbs')
    <a href="{{ route('applications.index') }}" class="soft hover:text-ink">Websites</a> <span class="muted">/</span>
    <a href="{{ route('import.create') }}" class="soft hover:text-ink">Upload a website</a> <span class="muted">/</span> <span class="text-ink">Review</span>
@endsection
@section('content')
@php
    $kinds = [
        'laravel' => ['Laravel application detected', 'layers', 'ok'],
        'php' => ['PHP website detected', 'file-code', 'ok'],
        'static' => ['Static website detected', 'globe', 'ok'],
        'unknown' => ['No website found in this archive', 'circle-alert', 'bad'],
    ];
    [$headline, $kindIcon, $tone] = $kinds[$found['type']];
    $suggested = \Illuminate\Support\Str::of($found['name'])->lower()->ascii()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->limit(26, '')->toString();
    $suggested = preg_match('/^[a-z][a-z0-9-]{1,24}[a-z0-9]$/', $suggested) === 1 ? $suggested : 'my-site';
    $laravel = $found['type'] === 'laravel';
@endphp

<x-page-head :title="$headline" :subtitle="$meta['name'].' · '.number_format($found['entries']).' files · '.number_format($found['bytes'] / 1048576, 1).' MB'" />

<div class="mx-auto grid max-w-3xl gap-5">
    <div class="card card-pad">
        <div class="flex items-start gap-4">
            <span @class(['grid h-12 w-12 flex-none place-items-center rounded-[13px]', 'bg-ok-soft text-ok' => $tone === 'ok', 'bg-bad-soft text-bad' => $tone === 'bad'])><x-icon :name="$kindIcon" :size="22" /></span>
            <dl class="kv flex-1">
                <dt>Kind</dt><dd>{{ ['laravel' => 'Laravel', 'php' => 'PHP', 'static' => 'Static (HTML)', 'unknown' => 'Unknown'][$found['type']] }}@if ($found['framework']) <span class="muted">· laravel/framework {{ $found['framework'] }}</span>@endif</dd>
                <dt>Public folder</dt><dd>{{ $found['document_root'] === 'public' ? 'public/' : 'the top folder' }}</dd>
                @if ($found['php'])<dt>PHP required</dt><dd class="mono">{{ $found['php'] }}</dd>@endif
                @if ($found['root'])<dt>Inside the ZIP</dt><dd>everything is in <span class="mono">{{ $found['root'] }}/</span>: its content becomes the website</dd>@endif
                <dt>Dependencies</dt><dd>{{ $found['composer'] ? 'Composer packages are installed on the server' : 'no Composer packages' }}{{ $found['package_json'] ? ', and the front end is built' : '' }}</dd>
            </dl>
        </div>
        @foreach ($found['notes'] as $note)
            <x-alert tone="info" class="mt-4">{{ $note }}</x-alert>
        @endforeach
        @if ($found['exposed_secrets'] !== [])
            <x-alert tone="warn" class="mt-4" title="The ZIP contains {{ implode(' and ', $found['exposed_secrets']) }}.">It is not used and not copied: CloudOps keeps your settings on the Environment page, with secrets hidden. You may want to change any password it contained.</x-alert>
        @endif
    </div>

    @if ($found['type'] === 'unknown')
        <x-alert tone="bad" title="Nothing to publish.">The archive has no index.php or index.html, in its top folder or in public/. Check you zipped the website itself, then upload again.</x-alert>
        <div><a class="btn btn-secondary" href="{{ route('import.create') }}"><x-icon name="arrow-left" :size="16" /> Upload another ZIP</a></div>
    @else
        <form method="POST" action="{{ route('import.store', $upload) }}" class="card">
            @csrf
            <div class="card-head"><div><h2>Your website</h2><p class="mt-1 text-[13px] soft">Check these and publish. Everything can be changed later.</p></div></div>
            <div class="card-pad grid gap-5">
                <div class="form-grid">
                    <div class="field">
                        <label class="label" for="name">Name</label>
                        <input class="input" id="name" name="name" value="{{ old('name', \Illuminate\Support\Str::headline($found['name'])) }}" maxlength="80" data-slug-source="#slug">
                    </div>
                    <div class="field">
                        <label class="label" for="slug">Identifier</label>
                        <input @class(['input mono', 'input-error' => $errors->has('slug')]) id="slug" name="slug" value="{{ old('slug', $suggested) }}" required pattern="[a-z][a-z0-9\-]{1,24}[a-z0-9]" maxlength="26">
                        <span class="help">Lower-case letters, digits and dashes; it cannot change later.</span>
                        @include('applications._adopt-backups')
                    </div>
                </div>
                @include('applications._account-field')
                <div class="field">
                    <label class="label" for="primary_domain">Domain</label>
                    <input @class(['input', 'input-error' => $errors->has('primary_domain')]) id="primary_domain" name="primary_domain" value="{{ old('primary_domain', $zones !== [] ? $suggested.'.'.$zones[0] : '') }}" required maxlength="253" placeholder="shop.example.com" autocapitalize="off" spellcheck="false">
                    @if ($zones !== [])<span class="help">Addresses under {{ implode(', ', $zones) }} get HTTPS automatically.</span>@endif
                </div>
                <div class="field">
                    <label class="label" for="additional_domains">Other domains <span class="font-normal muted">(optional)</span></label>
                    <input class="input" id="additional_domains" name="additional_domains" value="{{ old('additional_domains') }}" placeholder="www.shop.example.com" autocapitalize="off" spellcheck="false">
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label class="label" for="type">Run as</label>
                        <select class="select" id="type" name="type">
                            @if ($laravel)<option value="laravel" @selected(old('type', 'laravel') === 'laravel')>Laravel</option>@endif
                            @if ($found['type'] === 'static')
                                <option value="static" @selected(old('type', 'static') === 'static')>Static website (HTML, no PHP)</option>
                            @else
                                <option value="php" @selected(old('type', $laravel ? 'laravel' : 'php') === 'php')>PHP</option>
                            @endif
                        </select>
                    </div>
                    <div class="field">
                        <label class="label" for="document_root">Public folder</label>
                        <select class="select" id="document_root" name="document_root">
                            <option value="public" @selected(old('document_root', $found['document_root']) === 'public')>public/</option>
                            <option value="." @selected(old('document_root', $found['document_root']) === '.')>The top folder</option>
                        </select>
                    </div>
                    <div class="field">
                        <label class="label" for="php_version">PHP version</label>
                        <select class="select" id="php_version" name="php_version"><option value="8.3">PHP 8.3</option></select>
                    </div>
                </div>
                <label class="check"><input type="checkbox" name="database" value="1" @checked(old('database', $found['database']))> <span><strong class="font-medium">Create a MySQL database</strong><br><span class="text-[13px] soft">Its own user and password, written into the website's settings.</span></span></label>
                @if ($laravel)
                    <div class="grid gap-3 rounded-xl border border-line p-4">
                        <label class="check"><input type="checkbox" name="migrate" value="1" @checked(old('migrate', true))> <span>Create the database tables during the first deployment <span class="muted">(php artisan migrate)</span></span></label>
                        <div class="flex flex-wrap items-center gap-4">
                            <div class="field">
                                <label class="label" for="workers">Background workers</label>
                                <select class="select w-40" id="workers" name="workers">
                                    @foreach (range(0, 4) as $n)<option value="{{ $n }}" @selected((int) old('workers', 0) === $n)>{{ $n === 0 ? 'None' : $n }}</option>@endforeach
                                </select>
                            </div>
                            <label class="check mt-5"><input type="checkbox" name="scheduler" value="1" @checked(old('scheduler'))> <span>Run the scheduler every minute</span></label>
                        </div>
                    </div>
                @endif
                <details class="rounded-xl border border-line" @if ($errors->has('environment')) open @endif>
                    <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 font-medium">Extra settings (.env) <x-icon name="chevron-down" :size="15" class="muted" /></summary>
                    <div class="grid gap-2 border-t border-line p-4">
                        <textarea class="textarea code min-h-[110px]" name="environment" spellcheck="false" autocomplete="off" placeholder="MAIL_MAILER=smtp&#10;MAIL_HOST=smtp.example.com" aria-label="Extra settings">{{ old('environment') }}</textarea>
                        <span class="help">One <span class="mono">NAME=value</span> per line. The essentials (production mode, the address, a secure application key) are set for you.</span>
                    </div>
                </details>
            </div>
            <div class="card-foot">
                <button type="button" class="btn btn-ghost" data-import-cancel="{{ route('import.uploads.cancel', $upload) }}">Cancel</button>
                <button type="submit" class="btn btn-primary" data-loading="Creating…"><x-icon name="rocket" :size="16" /> Create and publish</button>
            </div>
        </form>
        <p class="text-center text-xs muted">CloudOps creates the website's own Linux user, folder, PHP pool, web server site and HTTPS certificate, extracts the files as that user, then deploys: dependencies, a test of the new version, and only then the switch.</p>
    @endif
</div>
@vite('resources/js/import.js')
@endsection
