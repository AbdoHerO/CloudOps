@extends('layouts.app')
@section('title', 'Upload a website')
@section('crumbs')
    <a href="{{ route('applications.index') }}" class="soft hover:text-ink">Websites</a> <span class="muted">/</span> <span class="text-ink">Upload a website</span>
@endsection
@section('content')
<x-page-head title="Upload a website" subtitle="Drop a ZIP of your website: CloudOps recognises it, prepares the server and puts it online." />

<div class="mx-auto grid max-w-3xl gap-5">
    <div class="card" data-import data-upload-url="{{ route('import.uploads.start') }}" data-upload-base="{{ url('/applications/import/uploads') }}" data-max="{{ $maxUpload }}">
        <label class="grid cursor-pointer place-items-center gap-3 rounded-[14px] border-2 border-dashed border-line-strong px-6 py-14 text-center hover:border-brand" data-drop>
            <span class="grid h-14 w-14 place-items-center rounded-2xl bg-brand-soft text-brand"><x-icon name="file-up" :size="26" /></span>
            <span class="text-base font-semibold">Drop your website's ZIP here</span>
            <span class="text-[13px] soft">or click to choose it · up to {{ intdiv($maxUpload, 1048576) }} MB</span>
            <input type="file" accept=".zip,application/zip" class="sr-only" data-import-input>
        </label>
        <div class="card-pad grid gap-2" data-import-progress hidden>
            <div class="flex items-center justify-between gap-3 text-[13px]"><span class="truncate font-medium" data-import-name></span><span class="muted" data-import-status></span></div>
            <progress class="progress" max="1" value="0" data-import-bar></progress>
        </div>
        <div class="card-pad pt-0" data-import-error hidden><x-alert tone="bad"><span data-import-error-text></span></x-alert></div>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        @foreach ([['layers', 'Laravel', 'artisan, composer.json and public/ are recognised; dependencies install on the server.'],
                   ['file-code', 'PHP', 'Any PHP website, served from public/ when it has one.'],
                   ['globe', 'Static', 'HTML, CSS and JavaScript with an index.html.']] as [$icon, $title, $text])
            <div class="card card-pad">
                <div class="flex items-center gap-2 font-medium"><x-icon :name="$icon" :size="16" class="text-brand" /> {{ $title }}</div>
                <p class="mt-1 text-[13px] soft">{{ $text }}</p>
            </div>
        @endforeach
    </div>

    <x-alert tone="info" title="Before you upload.">Leave out <span class="mono">vendor/</span>, <span class="mono">node_modules/</span> and your <span class="mono">.env</span>: they are rebuilt or managed on the server (a <span class="mono">.env</span> in the ZIP is never used; settings go on the website's Environment page). A ZIP made by GitHub's "Download ZIP" works as it is.</x-alert>
    <p class="text-center text-[13px] soft">Your code is on GitHub or GitLab? <a href="{{ route('applications.create') }}">Create the website from its repository</a> instead.</p>
</div>
@vite('resources/js/import.js')
@endsection
