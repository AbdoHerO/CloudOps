@extends('layouts.app')
@section('title', $application->label().' environment')
@section('content')
@include('applications._header')

@if ($env)
    @php $vars = \App\Applications\EnvFile::variables($env['content']); @endphp
    @if (! $env['exists'])
        <x-alert tone="info" class="mb-5">There are no settings yet: {{ $application->type === 'laravel' ? 'the first deployment creates them, with a secure application key.' : 'add them here, or the first deployment creates an empty file.' }}</x-alert>
    @endif
    @if ($application->isNextJs())
        <x-alert tone="info" class="mb-5">Read by <span class="mono">next build</span> and by the running website. Saving restarts it without downtime. <span class="mono">NEXT_PUBLIC_</span> values are built into the pages visitors download: deploy again after changing one, and never put a secret in one.</x-alert>
    @elseif ($application->hasRuntime())
        <x-alert tone="info" class="mb-5">Read by the running app (<span class="mono">process.env</span>, or the project's own <span class="mono">.env</span> loader) and by its build. Saving restarts it without downtime.</x-alert>
    @elseif ($application->isStatic())
        <x-alert tone="info" class="mb-5">Read by the build only (for example <span class="mono">VITE_API_URL</span>), at the next deployment. What the build uses ends up in the published files: never put a secret here.</x-alert>
    @endif
    <div class="grid gap-5 lg:grid-cols-3">
        <div class="card lg:col-span-2">
            <div class="card-head">
                <div>
                    <h2>Settings</h2>
                    <p class="mt-1 text-[13px] soft">The website's configuration (its <span class="mono">.env</span>). Secret values are hidden: CloudOps never shows them, even to you.</p>
                </div>
            </div>
            @if ($vars === [])
                <x-empty icon="key-round" title="No setting yet">Add the first one with the form on the right.</x-empty>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Name</th><th>Value</th><th class="w-12"></th></tr></thead>
                        <tbody>
                        @foreach ($vars as $var)
                            <tr>
                                <td class="mono font-medium">{{ $var['key'] }}</td>
                                <td class="max-w-[360px]">
                                    @if ($var['masked'])
                                        <span class="inline-flex items-center gap-1.5 soft"><x-icon name="lock" :size="13" /> hidden</span>
                                    @elseif ($var['value'] === '')
                                        <span class="muted">empty</span>
                                    @else
                                        <span class="mono block truncate" title="{{ $var['value'] }}">{{ $var['value'] }}</span>
                                    @endif
                                </td>
                                <td class="text-right">
                                    @unless ($var['key'] === 'APP_KEY')
                                        <form method="POST" action="{{ route('environment.unset', $application) }}" data-confirm="The website loses the setting {{ $var['key'] }}." data-confirm-title="Remove {{ $var['key'] }}?" data-confirm-label="Remove" data-confirm-danger>
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="key" value="{{ $var['key'] }}">
                                            <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Remove {{ $var['key'] }}"><x-icon name="trash-2" :size="14" /></button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="grid content-start gap-5">
            <div class="card">
                <div class="card-head"><h2>Add or change a setting</h2></div>
                <form method="POST" action="{{ route('environment.set', $application) }}" class="card-pad grid gap-4">
                    @csrf
                    <div class="field">
                        <label class="label" for="env-key">Name</label>
                        <input class="input mono" id="env-key" name="key" value="{{ old('key') }}" required maxlength="100" placeholder="MAIL_HOST" list="env-keys" autocomplete="off">
                        <datalist id="env-keys">@foreach ($vars as $var)<option value="{{ $var['key'] }}">@endforeach</datalist>
                    </div>
                    <div class="field">
                        <label class="label" for="env-value">Value</label>
                        <input class="input mono" id="env-value" name="value" maxlength="4000" autocomplete="off">
                        <span class="help">An existing name is replaced. Passwords and keys are hidden as soon as they are saved.</span>
                    </div>
                    <button type="submit" class="btn btn-primary" data-loading="Saving…"><x-icon name="save" :size="16" /> Save setting</button>
                </form>
            </div>
            <x-alert tone="info">The database settings are written automatically when you create a database. <span class="mono">APP_KEY</span> was generated once and never changes.</x-alert>
        </div>
    </div>

    <details class="section card">
        <summary class="card-head cursor-pointer list-none"><h2>Edit as a file</h2><span class="flex items-center gap-2 text-xs muted">for advanced users <x-icon name="chevron-down" :size="15" /></span></summary>
        <form method="POST" action="{{ route('environment.update', $application) }}" class="card-pad grid gap-3">
            @csrf
            @method('PUT')
            <p class="text-[13px] soft">Leave <span class="mono">KEY=***</span> to keep a hidden value; type a new value to replace it.@if (count($env['masked_keys']) > 0) Hidden: <span class="mono">{{ implode(', ', $env['masked_keys']) }}</span>.@endif</p>
            <textarea class="textarea code" name="content" spellcheck="false" autocomplete="off" aria-label=".env">{{ old('content', $env['content']) }}</textarea>
            <div><button type="submit" class="btn btn-secondary" data-loading="Saving…">Save the file</button></div>
        </form>
    </details>
@endif
@endsection
