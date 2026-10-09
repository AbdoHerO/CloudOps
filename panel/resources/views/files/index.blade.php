@extends('layouts.app')
@section('title', $application->label().' files')
@section('content')
@include('applications._header')

@php
    [$areaLabel, , $areaHelp] = \App\Files\Areas::ALL[$area];
    if ($area === 'live' && $application->isNextJs()) {
        // A Next.js website runs what it built: a changed source file needs a new deployment.
        $areaHelp = 'The running version, as built. Changing a file here has no effect until a restart, and source files need a new deployment (the build). Edit the repository and deploy instead.';
    }
    $readOnly = $area === 'logs';
    $entries = $listing['entries'] ?? [];
    $exists = $listing === null || ($listing['exists'] ?? true);
    $here = fn (array $q = []) => route('files.index', array_filter(['application' => $application, 'area' => $area, 'path' => $path] + $q, fn ($v) => $v !== '' && $v !== null));
    $at = fn (string $p) => route('files.index', array_filter(['application' => $application, 'area' => $area, 'path' => $p], fn ($v) => $v !== ''));
    $size = fn (int $b) => $b >= 1073741824 ? number_format($b / 1073741824, 1).' GB' : ($b >= 1048576 ? number_format($b / 1048576, 1).' MB' : ($b >= 1024 ? number_format($b / 1024, 0).' KB' : $b.' B'));
    $icon = function (array $e): string {
        if ($e['type'] === 'dir') return 'folder';
        if ($e['type'] === 'link') return 'link';
        $ext = strtolower(pathinfo($e['name'], PATHINFO_EXTENSION));
        return match (true) {
            in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'avif'], true) => 'file-image',
            in_array($ext, ['zip', 'gz', 'tgz', 'tar', 'rar', '7z'], true) => 'file-archive',
            in_array($ext, ['php', 'js', 'ts', 'css', 'scss', 'html', 'json', 'vue', 'xml', 'yml', 'yaml', 'sql'], true) => 'file-code',
            in_array($ext, ['txt', 'md', 'log', 'csv', 'ini', 'conf', 'env'], true) => 'file-text',
            default => 'file',
        };
    };
    $sortLink = fn (string $by) => $here(['sort' => $by === 'name' ? null : $by, 'page' => null]);
@endphp

<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <nav class="segmented" aria-label="Part of the website">
        @foreach (\App\Files\Areas::ALL as $key => [$label, $areaIcon])
            <a href="{{ route('files.index', ['application' => $application, 'area' => $key]) }}" @if ($key === $area) aria-current="page" @endif><x-icon :name="$areaIcon" :size="14" /> {{ $label }}</a>
        @endforeach
    </nav>
    <form method="GET" action="{{ route('files.index', $application) }}" class="flex items-center gap-2" role="search">
        <input type="hidden" name="area" value="{{ $area }}">
        @if ($path !== '')<input type="hidden" name="path" value="{{ $path }}">@endif
        <label for="file-search" class="sr-only">Search file names</label>
        <input class="input w-60" id="file-search" type="search" name="q" value="{{ $query }}" placeholder="Search file names…" maxlength="100">
    </form>
</div>

@if ($area === 'live')
    <x-alert tone="warn" class="mb-4" title="This is what visitors see now.">A change here applies at once, but the next deployment replaces it. @if ($application->isUploaded())For a lasting change, change Website files and publish.@else For a lasting change, change the code in the Git repository.@endif</x-alert>
@elseif ($area === 'source' && $application->isUploaded())
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-[12px] border border-line bg-surface px-4 py-3">
        <span class="text-[13px] soft"><x-icon name="info" :size="14" class="inline" /> This website is published from these files. After changing them, publish to put the changes online (checked first, with rollback).</span>
        <form method="POST" action="{{ route('deployments.store', $application) }}">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm" data-loading="Publishing…"><x-icon name="rocket" :size="14" /> Publish changes</button>
        </form>
    </div>
@elseif ($area === 'logs')
    <x-alert tone="info" class="mb-4">Deployment logs are read-only. Website logs are on the <a href="{{ route('logs.show', $application) }}">Logs</a> tab.</x-alert>
@endif

<div class="card overflow-visible" data-file-manager
     data-upload-url="{{ route('files.uploads.start', $application) }}"
     data-upload-base="{{ url('/applications/'.$application->slug.'/files/uploads') }}"
     data-area="{{ $area }}" data-dir="{{ $path }}" data-chunk="{{ $chunkBytes }}" data-max="{{ $maxUpload }}"
     @if ($readOnly) data-readonly @endif>
    <div class="card-head flex-wrap gap-3">
        <nav class="crumbs" aria-label="Folder">
            <a href="{{ $at('') }}" class="inline-flex items-center gap-1.5 font-medium text-ink"><x-icon :name="\App\Files\Areas::ALL[$area][1]" :size="15" /> {{ $areaLabel }}</a>
            @foreach (\App\Files\Areas::crumbs($path) as [$label, $crumb])
                <span class="sep">/</span>
                @if ($loop->last)<span class="font-medium text-ink">{{ $label }}</span>@else<a href="{{ $at($crumb) }}">{{ $label }}</a>@endif
            @endforeach
        </nav>
        @unless ($readOnly)
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="#dlg-folder"><x-icon name="folder-plus" :size="15" /> New folder</button>
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="#dlg-file"><x-icon name="file-plus" :size="15" /> New file</button>
                <label class="btn btn-secondary btn-sm cursor-pointer"><x-icon name="folder-up" :size="15" /> Upload folder<input type="file" class="sr-only" multiple webkitdirectory data-upload-input></label>
                <label class="btn btn-primary btn-sm cursor-pointer"><x-icon name="upload" :size="15" /> Upload files<input type="file" class="sr-only" multiple data-upload-input></label>
            </div>
        @endunless
    </div>

    {{-- shown by the script while files are selected --}}
    <div class="selection-bar" data-selection-bar hidden>
        <strong data-selection-count>0 selected</strong>
        <span class="flex-1"></span>
        <button type="button" class="btn btn-ghost btn-sm" data-selection-download><x-icon name="download" :size="14" /> Download</button>
        @unless ($readOnly)
            <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="#dlg-copy" data-dialog-selection><x-icon name="copy" :size="14" /> Copy</button>
            <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="#dlg-move" data-dialog-selection><x-icon name="move" :size="14" /> Move</button>
            <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="#dlg-archive" data-dialog-selection><x-icon name="file-archive" :size="14" /> Compress</button>
            <form method="POST" action="{{ route('files.job', ['application' => $application, 'operation' => 'delete']) }}" data-selection-form
                  data-confirm="The selected files and folders are deleted for good." data-confirm-title="Delete the selection?" data-confirm-label="Delete" data-confirm-danger>
                @csrf
                <input type="hidden" name="area" value="{{ $area }}"><input type="hidden" name="dir" value="{{ $path }}">
                <button type="submit" class="btn btn-danger-soft btn-sm"><x-icon name="trash-2" :size="14" /> Delete</button>
            </form>
        @endunless
        <button type="button" class="btn btn-ghost btn-sm btn-icon" data-selection-clear aria-label="Clear the selection"><x-icon name="x" :size="14" /></button>
    </div>

    <div class="uploads" data-upload-list hidden></div>

    @if ($error)
        <x-empty icon="circle-alert" title="This folder cannot be shown">{{ $error }}</x-empty>
    @elseif ($results !== null)
        <div class="flex items-center justify-between gap-3 border-b border-line px-[22px] py-3 text-[13px]">
            <span class="soft">{{ count($results['results']) }} result(s) for <strong class="text-ink">“{{ $query }}”</strong>{{ $results['truncated'] ? ' (more not shown: narrow the search)' : '' }}</span>
            <a href="{{ $here(['q' => null]) }}" class="btn btn-ghost btn-sm"><x-icon name="x" :size="14" /> Clear</a>
        </div>
        @if (count($results['results']) === 0)
            <x-empty icon="search" title="Nothing found">No file or folder name contains “{{ $query }}” here.</x-empty>
        @else
            <div class="divide">
                @foreach ($results['results'] as $r)
                    <a class="flex items-center gap-3 px-[22px] py-2.5 text-ink hover:bg-surface-2"
                       href="{{ $r['type'] === 'dir' ? $at($r['path']) : (($r['editable'] ?? false) ? route('files.edit', ['application' => $application, 'area' => $area, 'path' => $r['path']]) : $at(\App\Files\Areas::parent($r['path']))) }}">
                        <x-icon :name="$icon($r)" :size="17" @class(['file-icon', 'is-dir' => $r['type'] === 'dir']) />
                        <span class="min-w-0 truncate">{{ $r['name'] }}</span>
                        <span class="ml-auto truncate text-xs muted">/{{ \App\Files\Areas::parent($r['path']) }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    @elseif (! $exists)
        <x-empty icon="folder-up" title="No website files yet">
            Upload your website's files, or a ZIP of them, with the buttons above or by dropping them here. A ZIP can then be extracted in one click.
        </x-empty>
    @else
        {{-- no horizontal scrolling here (narrow screens drop the size and date columns), so the
             row menus can open past the table --}}
        <div class="table-wrap overflow-visible">
            <table class="table">
                <thead class="file-head">
                    <tr>
                        <th><input type="checkbox" class="check-box" data-select-all aria-label="Select everything" @disabled(count($entries) === 0)></th>
                        <th><a href="{{ $sortLink('name') }}" class="hover:text-ink">Name</a></th>
                        <th class="hidden sm:table-cell"><a href="{{ $sortLink('size') }}" class="hover:text-ink">Size</a></th>
                        <th class="hidden md:table-cell"><a href="{{ $sortLink('modified') }}" class="hover:text-ink">Modified</a></th>
                        <th class="w-12"></th>
                    </tr>
                </thead>
                <tbody>
                @if ($path !== '')
                    <tr class="file-row">
                        <td></td>
                        <td colspan="4"><a href="{{ $at(\App\Files\Areas::parent($path)) }}" class="inline-flex items-center gap-2 soft hover:text-ink"><x-icon name="arrow-left" :size="15" /> Up one folder</a></td>
                    </tr>
                @endif
                @forelse ($entries as $e)
                    @php
                        $p = \App\Files\Areas::join($path, $e['name']);
                        $isZip = $e['type'] === 'file' && str_ends_with(strtolower($e['name']), '.zip');
                        $editUrl = route('files.edit', ['application' => $application, 'area' => $area, 'path' => $p]);
                        $downloadUrl = route('files.download', ['application' => $application, 'area' => $area, 'path' => $p]);
                    @endphp
                    <tr class="file-row" data-entry data-path="{{ $p }}" data-type="{{ $e['type'] }}">
                        <td><input type="checkbox" class="check-box" value="{{ $p }}" data-select aria-label="Select {{ $e['name'] }}" @disabled($e['protected'] ?? false)></td>
                        <td class="max-w-0 w-full">
                            <div class="flex min-w-0 items-center gap-2.5">
                                <x-icon :name="($e['protected'] ?? false) ? 'lock' : $icon($e)" :size="17" @class(['file-icon', 'is-dir' => $e['type'] === 'dir']) />
                                @if ($e['type'] === 'dir')
                                    <a href="{{ $at($p) }}" class="truncate font-medium text-ink hover:text-brand">{{ $e['name'] }}</a>
                                @elseif ($e['protected'] ?? false)
                                    <span class="truncate">{{ $e['name'] }}</span>
                                    <span class="badge badge-plain" title="Protected: never opened or changed here">{{ str_starts_with($e['name'], '.env') ? 'Manage on Environment' : 'Protected' }}</span>
                                @elseif ($e['type'] === 'link')
                                    <span class="truncate">{{ $e['name'] }}</span> <span class="truncate text-xs muted">→ {{ $e['target'] ?? '' }}</span>
                                @elseif ($e['editable'] ?? false)
                                    <a href="{{ $editUrl }}" class="truncate text-ink hover:text-brand">{{ $e['name'] }}</a>
                                @else
                                    <a href="{{ $downloadUrl }}" class="truncate text-ink hover:text-brand">{{ $e['name'] }}</a>
                                @endif
                            </div>
                        </td>
                        <td class="hidden whitespace-nowrap soft sm:table-cell">{{ $e['type'] === 'file' ? $size($e['size']) : '' }}</td>
                        <td class="hidden whitespace-nowrap soft md:table-cell" title="{{ $e['modified'] }}">{{ \Illuminate\Support\Carbon::parse($e['modified'])->diffForHumans() }}</td>
                        <td class="text-right">
                            @unless (($e['protected'] ?? false) || $e['type'] === 'other')
                                <details class="menu">
                                    <summary class="btn btn-ghost btn-sm btn-icon" aria-label="Actions for {{ $e['name'] }}"><x-icon name="ellipsis" :size="16" /></summary>
                                    <div class="menu-list">
                                        @if ($e['type'] === 'dir')
                                            <a class="menu-item" href="{{ $at($p) }}"><x-icon name="folder-open" :size="15" /> Open</a>
                                        @elseif ($e['editable'] ?? false)
                                            <a class="menu-item" href="{{ $editUrl }}"><x-icon name="pencil" :size="15" /> Edit</a>
                                        @endif
                                        @if ($e['type'] !== 'link')
                                            <a class="menu-item" href="{{ $downloadUrl }}"><x-icon name="download" :size="15" /> Download{{ $e['type'] === 'dir' ? ' as ZIP' : '' }}</a>
                                        @endif
                                        @unless ($readOnly)
                                            @if ($isZip)
                                                <button type="button" class="menu-item" data-dialog-open="#dlg-extract" data-dialog-values="{{ json_encode(['path' => $p, 'to' => preg_replace('/\.zip$/i', '', $e['name'])]) }}"><x-icon name="file-archive" :size="15" /> Extract…</button>
                                            @endif
                                            <div class="menu-sep"></div>
                                            <button type="button" class="menu-item" data-dialog-open="#dlg-rename" data-dialog-values="{{ json_encode(['path' => $p, 'name' => $e['name']]) }}"><x-icon name="pencil" :size="15" /> Rename…</button>
                                            <button type="button" class="menu-item" data-dialog-open="#dlg-copy" data-dialog-values="{{ json_encode(['paths[]' => $p]) }}"><x-icon name="copy" :size="15" /> Copy to…</button>
                                            <button type="button" class="menu-item" data-dialog-open="#dlg-move" data-dialog-values="{{ json_encode(['paths[]' => $p]) }}"><x-icon name="move" :size="15" /> Move to…</button>
                                            <div class="menu-sep"></div>
                                            <form method="POST" action="{{ route('files.job', ['application' => $application, 'operation' => 'delete']) }}"
                                                  data-confirm="{{ $e['name'] }} is deleted for good{{ $e['type'] === 'dir' ? ', with everything in it' : '' }}." data-confirm-title="Delete {{ $e['name'] }}?" data-confirm-label="Delete" data-confirm-danger>
                                                @csrf
                                                <input type="hidden" name="area" value="{{ $area }}"><input type="hidden" name="dir" value="{{ $path }}"><input type="hidden" name="paths[]" value="{{ $p }}">
                                                <button type="submit" class="menu-item danger"><x-icon name="trash-2" :size="15" /> Delete</button>
                                            </form>
                                        @endunless
                                    </div>
                                </details>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><x-empty icon="folder-open" title="This folder is empty">@unless ($readOnly)Drop files here, or use Upload.@endunless</x-empty></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if (($listing['total'] ?? 0) > ($listing['limit'] ?? 200))
            @php $pages = (int) ceil($listing['total'] / $listing['limit']); @endphp
            <div class="card-foot">
                <span class="text-xs muted">{{ $listing['total'] }} items · page {{ $page }} of {{ $pages }}</span>
                <div class="flex gap-2">
                    @if ($page > 1)<a class="btn btn-secondary btn-sm" href="{{ $here(['page' => $page - 1]) }}">Previous</a>@endif
                    @if ($page < $pages)<a class="btn btn-secondary btn-sm" href="{{ $here(['page' => $page + 1]) }}">Next</a>@endif
                </div>
            </div>
        @elseif ($listing['truncated'] ?? false)
            <div class="card-foot text-xs muted">This folder holds more items than can be shown; search for a name to find one.</div>
        @endif
    @endif

    <div class="drop-hint place-items-center gap-2 border-t border-line p-8 text-center text-brand"><x-icon name="upload" :size="22" /><strong>Drop to upload into /{{ $path }}</strong></div>

    @unless ($readOnly)
        <noscript>
            <form method="POST" action="{{ route('files.upload', $application) }}" enctype="multipart/form-data" class="card-foot justify-start">
                @csrf
                <input type="hidden" name="area" value="{{ $area }}"><input type="hidden" name="dir" value="{{ $path }}">
                <input type="file" name="files[]" multiple required>
                <button type="submit" class="btn btn-secondary btn-sm">Upload (up to 10 MB each)</button>
            </form>
        </noscript>
    @endunless
</div>

<p class="mt-3 flex items-center gap-2 text-xs muted"><x-icon name="shield-check" :size="14" /> {{ $areaHelp }} Files are handled as the website's own user; .env files and private keys are never shown.</p>

@unless ($readOnly)
    @include('files._dialogs')
@endunless
@vite('resources/js/files.js')
@endsection
