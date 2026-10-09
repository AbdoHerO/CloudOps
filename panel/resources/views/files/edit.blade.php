@extends('layouts.app')
@section('title', basename($path).' · '.$application->label())
@section('content')
@include('applications._header')

@php
    $dir = \App\Files\Areas::parent($path);
    $back = route('files.index', array_filter(['application' => $application, 'area' => $area, 'path' => $dir], fn ($v) => $v !== ''));
    $download = route('files.download', ['application' => $application, 'area' => $area, 'path' => $path]);
    $readOnly = $area === 'logs';
@endphp

@if ($area === 'live')
    <x-alert tone="warn" class="mb-4" title="Live version.">A save applies at once, but the next deployment replaces it.</x-alert>
@endif

<div class="card overflow-hidden">
    <div class="card-head flex-wrap gap-3">
        <nav class="crumbs" aria-label="File">
            <a href="{{ route('files.index', ['application' => $application, 'area' => $area]) }}" class="inline-flex items-center gap-1.5"><x-icon :name="\App\Files\Areas::ALL[$area][1]" :size="15" /> {{ \App\Files\Areas::ALL[$area][0] }}</a>
            @foreach (\App\Files\Areas::crumbs($path) as [$label, $crumb])
                <span class="sep">/</span>
                @if ($loop->last)<span class="font-medium text-ink">{{ $label }}</span>@else<a href="{{ route('files.index', ['application' => $application, 'area' => $area, 'path' => $crumb]) }}">{{ $label }}</a>@endif
            @endforeach
        </nav>
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs muted" data-editor-status>{{ number_format($file['size'] / 1024, 1) }} KB · {{ $language === 'text' ? 'plain text' : strtoupper($language) }}</span>
            <a class="btn btn-ghost btn-sm" href="{{ $download }}"><x-icon name="download" :size="14" /> Download</a>
            <a class="btn btn-secondary btn-sm" href="{{ $back }}"><x-icon name="arrow-left" :size="14" /> Back</a>
            @if (isset($file['content']) && ! $readOnly)
                <button type="submit" form="editor-form" class="btn btn-primary btn-sm" data-editor-save><x-icon name="save" :size="14" /> Save</button>
            @endif
        </div>
    </div>
    @if ($file['too_large'] ?? false)
        <x-empty icon="file" title="Too large for the editor">This file is {{ number_format($file['size'] / 1048576, 1) }} MB; the editor opens files up to 2 MB. Download it instead.</x-empty>
    @elseif ($file['binary'] ?? false)
        <x-empty icon="file" title="Not a text file">This file holds binary data (an image, an archive, a font…). Download it to open it on your computer.</x-empty>
    @else
        <form method="POST" action="{{ route('files.save', $application) }}" id="editor-form" data-editor-form class="editor-shell">
            @csrf
            @method('PUT')
            <input type="hidden" name="area" value="{{ $area }}">
            <input type="hidden" name="path" value="{{ $path }}">
            <input type="hidden" name="sha256" value="{{ $file['sha256'] }}">
            <textarea class="textarea code w-full" name="content" data-editor data-language="{{ $language }}" spellcheck="false" autocomplete="off" aria-label="Content of {{ basename($path) }}" @readonly($readOnly)>{{ old('content', $file['content']) }}</textarea>
            <noscript><div class="card-foot"><button type="submit" class="btn btn-primary">Save</button></div></noscript>
        </form>
    @endif
</div>
<p class="mt-3 text-xs muted">Ctrl+S (⌘S) saves. Ctrl+F searches, Ctrl+H replaces. If the file changes on the server meanwhile, the save is refused so nothing is overwritten by mistake.</p>
@vite('resources/js/editor.js')
@endsection
