@extends('layouts.app')
@section('title', 'Domains & SSL')
@section('crumbs', 'Domains & SSL')
@section('content')
<x-page-head title="Domains & SSL" subtitle="Your domains, each independent: its Cloudflare setup, its HTTPS certificate, its DNS records and the websites under it.">
    @can('admin')<a class="btn btn-secondary" href="{{ route('https.index') }}"><x-icon name="badge-check" :size="16" /> Certificates</a>@endcan
</x-page-head>

<div class="grid gap-5 lg:grid-cols-3">
    <div class="card lg:col-span-2">
        @if ($domains->isEmpty())
            <x-empty icon="globe" title="No domain yet">Add a domain you own, such as myshop.com: CloudOps guides you through Cloudflare, HTTPS and the DNS records of your websites.</x-empty>
        @else
            <div class="divide">
                @foreach ($domains as $d)
                    <a href="{{ route('managed.show', $d) }}" class="flex items-center gap-4 px-[22px] py-4 text-ink hover:bg-surface-2">
                        <span class="grid h-10 w-10 flex-none place-items-center rounded-[11px] bg-brand-soft text-brand"><x-icon :name="$d->ssl_status === 'active' ? 'lock' : 'globe'" :size="18" /></span>
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="font-medium">{{ $d->name }}</span>
                                <x-badge :tone="\App\Models\Domain::TONES[$d->status] ?? 'plain'">{{ \App\Models\Domain::STATES[$d->status] ?? $d->status }}</x-badge>
                                @if ($d->dns_connected)<span class="chip"><x-icon name="link" :size="12" /> DNS connected</span>@endif
                            </span>
                            <span class="mt-0.5 block truncate text-[13px] soft">{{ $d->message ?? 'Open it to run the first check.' }}</span>
                        </span>
                        <span class="hidden flex-none text-right text-xs muted sm:block">
                            @if (auth()->user()->is_admin && $d->account)<span class="block">{{ $d->account->name }}</span>@endif
                            {{ $d->checked_at ? 'checked '.$d->checked_at->diffForHumans() : 'not checked yet' }}
                        </span>
                        <x-icon name="chevron-right" :size="16" class="flex-none muted" />
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    <div class="grid content-start gap-5">
        @can('create-website')
            <div class="card">
                <div class="card-head"><h2>Add a domain</h2></div>
                <form method="POST" action="{{ route('managed.store') }}" class="card-pad grid gap-4">
                    @csrf
                    <div class="field">
                        <label class="label" for="name">Domain</label>
                        <input @class(['input', 'input-error' => $errors->has('name')]) id="name" name="name" value="{{ old('name') }}" required placeholder="myshop.com" maxlength="253" autocapitalize="off" spellcheck="false">
                        <span class="help">A domain you bought, such as myshop.com. Buying domains stays with your registrar.</span>
                    </div>
                    @include('applications._account-field')
                    <button type="submit" class="btn btn-primary"><x-icon name="plus" :size="16" /> Add domain</button>
                </form>
            </div>
        @endcan
        <div class="card card-pad grid gap-3 text-[13px] soft">
            <div class="flex gap-2.5"><x-icon name="cloud" :size="16" class="mt-0.5 flex-none text-brand" /><span>Each domain is on Cloudflare: its traffic is proxied and protected there, and its certificate comes from Cloudflare's Origin CA.</span></div>
            <div class="flex gap-2.5"><x-icon name="lock" :size="16" class="mt-0.5 flex-none text-brand" /><span>Private keys and Cloudflare tokens stay on this server and are never shown again.</span></div>
            <div class="flex gap-2.5"><x-icon name="layers" :size="16" class="mt-0.5 flex-none text-brand" /><span>A domain has as many addresses as you need (www, shop, api, admin…), each showing one of your websites.</span></div>
        </div>
    </div>
</div>
@endsection
