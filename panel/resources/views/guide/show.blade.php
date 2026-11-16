@extends('layouts.app')
@section('title', 'Video guide')
@section('crumbs', 'Video guide')
@section('content')
<x-page-head title="Video guide" subtitle="About six minutes, narrated in French with subtitles: publishing and running websites by hand, then handing the work to an AI agent through MCP." />

@if (! $available)
    <section class="card">
        <x-empty icon="circle-play" title="The video guide is not on this server yet">
            Copy <span class="mono">guide.mp4</span>, with <span class="mono">guide.vtt</span>, <span class="mono">chapters.json</span> and <span class="mono">poster.jpg</span>, into the panel's <span class="mono">storage/app/guide</span> folder (on a server: <span class="mono">/srv/cloudops/panel/shared/storage/app/guide</span>, owned by the panel user).
        </x-empty>
    </section>
@else
    <div class="grid gap-5 xl:grid-cols-[1fr_320px]">
        <section class="card overflow-hidden">
            <video class="block aspect-video w-full bg-black" controls preload="metadata" playsinline data-guide-video @if ($poster) poster="{{ route('guide.poster') }}" @endif>
                <source src="{{ route('guide.video') }}" type="video/mp4">
                @if ($captions)<track kind="subtitles" srclang="fr" label="Français" src="{{ route('guide.captions') }}" default>@endif
            </video>
        </section>
        <section class="card">
            <div class="card-head"><div><h2>Chapters</h2><p class="mt-1 text-[13px] soft">Click one to jump to it.</p></div></div>
            @if ($chapters === [])
                <div class="card-pad text-[13px] muted">No chapter list for this video.</div>
            @else
                <ol class="grid gap-1 p-3">
                    @foreach ($chapters as $chapter)
                        <li><button type="button" class="nav-link w-full text-left" data-guide-seek="{{ $chapter['start'] }}"><span class="mono w-10 flex-none text-xs muted">{{ $chapter['time'] }}</span> {{ $chapter['title'] }}</button></li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
@endif
@endsection
