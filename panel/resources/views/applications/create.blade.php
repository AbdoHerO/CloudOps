@extends('layouts.app')
@section('title', 'New website')
@section('crumbs')
    <a href="{{ route('applications.index') }}" class="soft hover:text-ink">Websites</a> <span class="muted">/</span> <span class="text-ink">New website</span>
@endsection
@section('content')
@php
    $steps = [
        'website' => ['Website', ['name', 'slug', 'type', 'php_version', 'account']],
        'source' => ['Source code', ['repository_url', 'branch']],
        'domain' => ['Domain', ['primary_domain', 'additional_domains']],
        'options' => ['Options', ['database', 'migrate_on_deploy', 'workers', 'scheduler', 'document_root', 'spa_fallback', 'memory_mb', 'health_path', 'environment']],
        'review' => ['Review', []],
    ];
    $start = 0;
    foreach (array_values($steps) as $i => [, $fields]) {
        if (collect($fields)->contains(fn ($f) => $errors->has($f))) {
            $start = $i;
            break;
        }
    }
    $full = $capacity && $capacity['applications']['count'] >= $capacity['applications']['limit'];
@endphp

<x-page-head title="New website" subtitle="Answer a few questions; CloudOps prepares everything on the server. You publish the website right after." />

@if ($full)
    <x-alert tone="warn" class="mb-5" title="This server is full.">It is set up for {{ $capacity['applications']['limit'] }} websites and already has {{ $capacity['applications']['count'] }}: a new one would be refused.</x-alert>
@endif

<form method="POST" action="{{ route('applications.store') }}" class="mx-auto max-w-3xl" data-wizard data-wizard-start="{{ $start }}" novalidate>
    @csrf
    <nav class="wizard-nav wizard-only" aria-label="Steps">
        @foreach (array_values($steps) as $i => [$label])
            <button type="button" data-wizard-go="{{ $i }}"><span class="wizard-num">{{ $i + 1 }}</span>{{ $label }}</button>
        @endforeach
    </nav>

    {{-- 1. Website --}}
    <section class="card" data-wizard-step>
        <div class="card-head"><div><h2>Your website</h2><p class="mt-1 text-[13px] soft">What is it called, and what is it built with?</p></div></div>
        <div class="card-pad grid gap-5">
            <div class="form-grid">
                <div class="field">
                    <label class="label" for="name">Name</label>
                    <input class="input" id="name" name="name" value="{{ old('name') }}" maxlength="80" placeholder="My shop" data-slug-source="#slug" autofocus>
                    <span class="help">Shown in the panel.</span>
                </div>
                <div class="field">
                    <label class="label" for="slug">Identifier</label>
                    <input @class(['input mono', 'input-error' => $errors->has('slug')]) id="slug" name="slug" value="{{ old('slug') }}" required pattern="[a-z][a-z0-9\-]{1,24}[a-z0-9]" maxlength="26" placeholder="my-shop" data-summary-source>
                    <span class="help">Lower-case letters, digits and dashes (3 to 26). Used on the server; it cannot be changed later.</span>
                    @include('applications._adopt-backups')
                </div>
            </div>
            @include('applications._account-field')
            <fieldset class="grid gap-2">
                <legend class="label mb-2">Built with</legend>
                <div class="choices">
                    <label class="choice">
                        <input type="radio" name="type" value="laravel" @checked(old('type', 'laravel') === 'laravel') data-summary-source data-summary-label="Laravel">
                        <span class="choice-icon"><x-icon name="layers" :size="18" /></span>
                        <span><strong>Laravel</strong><span class="choice-text">Composer, front-end build, migrations, queues and scheduler handled for you.</span></span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="type" value="php" @checked(old('type') === 'php') data-summary-source data-summary-label="Plain PHP">
                        <span class="choice-icon"><x-icon name="file-code" :size="18" /></span>
                        <span><strong>Plain PHP</strong><span class="choice-text">Any PHP website: files served as they are, Composer if present.</span></span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="type" value="static" @checked(old('type') === 'static') data-summary-source data-summary-label="Static site">
                        <span class="choice-icon"><x-icon name="app-window" :size="18" /></span>
                        <span><strong>Static site</strong><span class="choice-text">HTML, or a React, Vue, Vite or Next.js static export built from Git. No server code.</span></span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="type" value="nextjs" @checked(old('type') === 'nextjs') data-summary-source data-summary-label="Next.js">
                        <span class="choice-icon"><x-icon name="hexagon" :size="18" /></span>
                        <span><strong>Next.js</strong><span class="choice-text">Server rendering, API routes, middleware and images: its own Node.js process.</span></span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="type" value="node" @checked(old('type') === 'node') data-summary-source data-summary-label="Node.js app">
                        <span class="choice-icon"><x-icon name="server" :size="18" /></span>
                        <span><strong>Node.js app</strong><span class="choice-text">Any Node.js server (Express, Fastify, plain http…) started with <span class="mono">npm start</span>.</span></span>
                    </label>
                </div>
            </fieldset>
            <div class="field max-w-[200px]" data-show-for-type="laravel php">
                <label class="label" for="php_version">PHP version</label>
                <select class="select" id="php_version" name="php_version"><option value="8.3">PHP 8.3</option></select>
            </div>
            <p class="flex gap-2 text-[13px] soft" data-show-for-type="nextjs"><x-icon name="info" :size="15" class="mt-0.5 flex-none" /> The server's Node.js runs <span class="mono">npm ci</span> and <span class="mono">next build</span>, then <span class="mono">next start</span> as the website's own user. The repository needs a <span class="mono">package-lock.json</span>.</p>
            <p class="flex gap-2 text-[13px] soft" data-show-for-type="node"><x-icon name="info" :size="15" class="mt-0.5 flex-none" /> The server's Node.js runs <span class="mono">npm ci</span> (and <span class="mono">npm run build</span> if there is one), then <span class="mono">npm start</span> as the website's own user. The app must listen on the port in <span class="mono">PORT</span> and on <span class="mono">127.0.0.1</span> (given in <span class="mono">HOST</span>); the repository needs a <span class="mono">package-lock.json</span>.</p>
        </div>
        @include('applications._wizard-foot', ['first' => true])
    </section>

    {{-- 2. Source --}}
    <section class="card section" data-wizard-step>
        <div class="card-head"><div><h2>Source code</h2><p class="mt-1 text-[13px] soft">Where CloudOps gets the website's code from at each deployment.</p></div></div>
        <div class="card-pad grid gap-5">
            <div class="choices">
                <label class="choice">
                    <input type="radio" name="source" value="git" checked>
                    <span class="choice-icon"><x-icon name="git-branch" :size="18" /></span>
                    <span><strong>Git repository</strong><span class="choice-text">GitHub, GitLab or any Git host. Deploys again with one click or on every push.</span></span>
                </label>
                <a class="choice text-ink" href="{{ route('import.create') }}">
                    <span class="choice-icon"><x-icon name="file-up" :size="18" /></span>
                    <span><strong>Upload a ZIP</strong><span class="choice-text">Your website's files in a ZIP: recognised automatically, published from the File Manager.</span></span>
                </a>
            </div>
            <div class="field">
                <label class="label" for="repository_url">Repository address</label>
                <input @class(['input mono', 'input-error' => $errors->has('repository_url')]) id="repository_url" name="repository_url" value="{{ old('repository_url') }}" required maxlength="300" placeholder="git@github.com:you/shop.git" data-summary-source>
                <span class="help">For a private repository use the SSH address (<span class="mono">git@github.com:owner/repo.git</span>): CloudOps shows you a read-only key to add on GitHub after creation. A public one can use <span class="mono">https://</span>. Never an address containing a password or token.</span>
            </div>
            <div class="field max-w-xs">
                <label class="label" for="branch">Branch</label>
                <input class="input mono" id="branch" name="branch" value="{{ old('branch', 'main') }}" required maxlength="100" data-summary-source>
            </div>
        </div>
        @include('applications._wizard-foot')
    </section>

    {{-- 3. Domain --}}
    <section class="card section" data-wizard-step>
        <div class="card-head"><div><h2>Domain</h2><p class="mt-1 text-[13px] soft">The address visitors type to reach the website.</p></div></div>
        <div class="card-pad grid gap-5">
            <div class="field">
                <label class="label" for="primary_domain">Main domain</label>
                <input @class(['input', 'input-error' => $errors->has('primary_domain')]) id="primary_domain" name="primary_domain" value="{{ old('primary_domain') }}" required maxlength="253" placeholder="{{ $zones !== [] ? 'shop.'.$zones[0] : 'shop.example.com' }}" pattern="[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+" data-summary-source autocapitalize="off" spellcheck="false">
                @if ($zones !== [])
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-[13px] soft">
                        <span>Suggestions:</span>
                        @foreach ($zones as $zone)
                            <button type="button" class="chip hover:text-ink" data-fill="#primary_domain" data-fill-template="{slug}.{{ $zone }}"><x-icon name="sparkles" :size="13" /> <span data-fill-preview>{{ old('slug') ?: 'my-site' }}</span>.{{ $zone }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            @if ($zones !== [])
                <x-alert tone="ok" title="Automatic HTTPS.">Any address under {{ implode(', ', $zones) }} gets a certificate as soon as the website is created, renewed by itself.</x-alert>
            @endif
            <div class="field">
                <label class="label" for="additional_domains">Other domains <span class="font-normal muted">(optional)</span></label>
                <input class="input" id="additional_domains" name="additional_domains" value="{{ old('additional_domains') }}" placeholder="www.shop.example.com" data-summary-source autocapitalize="off" spellcheck="false">
                <span class="help">Separated by spaces or commas, up to 10 in all. A domain already used on this server is refused.</span>
            </div>
            <p class="flex gap-2 text-[13px] soft"><x-icon name="info" :size="15" class="mt-0.5 flex-none" /> Each domain needs a DNS record pointing to this server. The website's Domains page shows exactly what to add and checks it for you.</p>
        </div>
        @include('applications._wizard-foot')
    </section>

    {{-- 4. Options --}}
    <section class="card section" data-wizard-step>
        <div class="card-head"><div><h2>Options</h2><p class="mt-1 text-[13px] soft">The defaults suit most websites. Everything can be changed later.</p></div></div>
        <div class="card-pad grid gap-5">
            <div data-show-for-type="laravel php nextjs node">
                <label class="check"><input type="checkbox" name="database" value="1" @checked(old('database', old('_token') === null)) data-summary-source data-summary-label="Yes"> <span><strong class="font-medium">Create a MySQL database</strong><br><span class="text-[13px] soft">Its own user and password, written into the website's settings (<span class="mono">.env</span>) automatically.</span></span></label>
            </div>
            <div class="grid gap-4 rounded-xl border border-line p-4" data-show-for-type="static">
                <div class="field max-w-sm">
                    <label class="label" for="static_root">Folder to publish</label>
                    <select class="select" id="static_root" name="document_root" data-summary-source>
                        <option value="." @selected(old('document_root', '.') === '.')>The repository root (plain HTML)</option>
                        <option value="dist" @selected(old('document_root') === 'dist')>dist/ (Vite, Vue, React with Vite)</option>
                        <option value="build" @selected(old('document_root') === 'build')>build/ (Create React App)</option>
                        <option value="out" @selected(old('document_root') === 'out')>out/ (Next.js static export)</option>
                        <option value="public" @selected(old('document_root') === 'public')>public/</option>
                    </select>
                    <span class="help">With a <span class="mono">build</span> script in <span class="mono">package.json</span>, each deployment runs <span class="mono">npm ci</span> and <span class="mono">npm run build</span> (a <span class="mono">package-lock.json</span> is required), then publishes this folder.</span>
                </div>
                <label class="check"><input type="checkbox" name="spa_fallback" value="1" @checked(old('spa_fallback')) data-summary-source data-summary-label="On"> <span><strong class="font-medium">Single-page app</strong><br><span class="text-[13px] soft">Addresses that are not files open <span class="mono">index.html</span>, so React Router or Vue Router pages work on reload and from links. Leave off for a multi-page site (missing pages answer 404).</span></span></label>
            </div>
            <div class="grid gap-4 rounded-xl border border-line p-4" data-show-for-type="nextjs node">
                <div class="field max-w-xs">
                    <label class="label" for="memory_mb">Memory limit</label>
                    <select class="select" id="memory_mb" name="memory_mb" data-summary-source>
                        @foreach ([256, 512, 1024, 2048] as $mb)
                            <option value="{{ $mb }}" @selected((int) old('memory_mb', 512) === $mb)>{{ $mb >= 1024 ? ($mb / 1024).' GB' : $mb.' MB' }}</option>
                        @endforeach
                    </select>
                    <span class="help">The most memory the website's Node.js process may use; it restarts by itself if it ever crashes. Changeable later without downtime.</span>
                </div>
            </div>
            <div class="grid gap-4 rounded-xl border border-line p-4" data-show-for-type="laravel">
                <div class="flex flex-wrap items-center gap-4">
                    <div class="field">
                        <label class="label" for="workers">Background workers</label>
                        <select class="select w-40" id="workers" name="workers" data-summary-source>
                            @foreach (range(0, 4) as $n)
                                <option value="{{ $n }}" @selected((int) old('workers', 0) === $n)>{{ $n === 0 ? 'None' : $n }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label class="check mt-5"><input type="checkbox" name="scheduler" value="1" @checked(old('scheduler')) data-summary-source data-summary-label="On"> <span>Run the scheduler every minute</span></label>
                </div>
                <span class="help">For Laravel queues and scheduled tasks. They start after the first successful deployment.</span>
                <label class="check"><input type="checkbox" name="migrate_on_deploy" value="1" @checked(old('migrate_on_deploy'))> <span>Update the database structure on automatic deployments (from Git pushes)</span></label>
            </div>
            <details class="rounded-xl border border-line" @if ($errors->hasAny(['document_root', 'health_path', 'environment'])) open @endif>
                <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 font-medium">Advanced settings <x-icon name="chevron-down" :size="15" class="muted" /></summary>
                <div class="grid gap-4 border-t border-line p-4">
                    <div class="form-grid">
                        <div class="field" data-show-for-type="laravel php">
                            <label class="label" for="document_root">Public folder</label>
                            <select class="select" id="document_root" name="document_root">
                                <option value="" @selected(old('document_root', '') === '')>Automatic (public/ for Laravel)</option>
                                <option value="public" @selected(old('document_root') === 'public')>public/</option>
                                <option value="." @selected(old('document_root') === '.')>The repository root</option>
                            </select>
                        </div>
                        <div class="field">
                            <label class="label" for="health_path">Health check page</label>
                            <input class="input mono" id="health_path" name="health_path" value="{{ old('health_path') }}" maxlength="200" placeholder="/up for Laravel, / otherwise">
                            <span class="help">Must answer before a new version takes the traffic.</span>
                        </div>
                    </div>
                    <div class="field">
                        <label class="label" for="environment">Extra settings (.env)</label>
                        <textarea class="textarea code min-h-[120px]" id="environment" name="environment" spellcheck="false" autocomplete="off" placeholder="MAIL_MAILER=smtp&#10;MAIL_HOST=smtp.example.com">{{ old('environment') }}</textarea>
                        <span class="help" data-show-for-type="laravel php">One <span class="mono">NAME=value</span> per line. CloudOps already sets the essentials (production mode, debug off, the website address and a secure application key).</span>
                        <span class="help" data-show-for-type="node">One <span class="mono">NAME=value</span> per line, in the app's <span class="mono">.env</span> (database settings are added for you when you create a database).</span>
                        <span class="help" data-show-for-type="nextjs">One <span class="mono">NAME=value</span> per line, read by <span class="mono">next build</span> and the running server. <span class="mono">NEXT_PUBLIC_</span> values are built into the pages visitors download: never put a secret there.</span>
                        <span class="help" data-show-for-type="static">One <span class="mono">NAME=value</span> per line, read by the build only (for example <span class="mono">VITE_API_URL</span>). Whatever the build uses ends up in the published files: never put a secret here.</span>
                    </div>
                </div>
            </details>
        </div>
        @include('applications._wizard-foot')
    </section>

    {{-- 5. Review --}}
    <section class="card section" data-wizard-step>
        <div class="card-head"><div><h2>Review and create</h2><p class="mt-1 text-[13px] soft">Nothing is published yet: you deploy the website from its page right after.</p></div></div>
        <dl class="kv card-pad wizard-only">
            <dt>Identifier</dt><dd class="mono" data-summary="slug">—</dd>
            <dt>Built with</dt><dd data-summary="type">—</dd>
            <dt>Repository</dt><dd><span class="mono" data-summary="repository_url">—</span> <span class="muted">·</span> <span class="mono" data-summary="branch">—</span></dd>
            <dt>Main domain</dt><dd data-summary="primary_domain">—</dd>
            <dt>Other domains</dt><dd data-summary="additional_domains" data-summary-empty="None">—</dd>
            <dt data-show-for-type="laravel php nextjs node">Database</dt><dd data-show-for-type="laravel php nextjs node" data-summary="database" data-summary-empty="No">—</dd>
            <dt data-show-for-type="static">Folder to publish</dt><dd data-show-for-type="static" data-summary="document_root">—</dd>
            <dt data-show-for-type="static">Single-page app</dt><dd data-show-for-type="static" data-summary="spa_fallback" data-summary-empty="Off">—</dd>
            <dt data-show-for-type="nextjs node">Memory limit</dt><dd data-show-for-type="nextjs node" data-summary="memory_mb">—</dd>
            <dt data-show-for-type="laravel">Workers</dt><dd data-show-for-type="laravel"><span data-summary="workers">0</span> <span class="muted">·</span> scheduler <span data-summary="scheduler" data-summary-empty="off">—</span></dd>
        </dl>
        <div class="card-pad pt-0">
            <x-alert tone="info">Creating takes a few seconds: CloudOps creates the website's own Linux user, folders, web server site and HTTPS certificate (and its PHP pool, or for Next.js its process), without touching the other websites.</x-alert>
        </div>
        <div class="card-foot">
            <button type="button" class="btn btn-ghost wizard-only" data-wizard-back><x-icon name="arrow-left" :size="16" /> Back</button>
            <button type="submit" class="btn btn-primary" data-loading="Creating…" @disabled($full)><x-icon name="check" :size="16" /> Create website</button>
        </div>
    </section>
</form>
@endsection
