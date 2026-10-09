@extends('layouts.app')
@section('title', $domain->name)
@section('crumbs')
    <a href="{{ route('managed.index') }}" class="soft hover:text-ink">Domains &amp; SSL</a> <span class="muted">/</span> <span class="text-ink">{{ $domain->name }}</span>
@endsection
@section('content')
@php
    $operate = auth()->user()->can('operate', $domain);
    $owner = auth()->user()->can('delete', $domain);
    $onCloudflare = $domain->nameserver_status === 'cloudflare' || $domain->cloudflare_status === 'active';
    $dnsLabels = ['ok' => ['ok', 'Correct'], 'proxied' => ['ok', 'Correct (proxied)'], 'missing' => ['bad', 'Missing'], 'elsewhere' => ['warn', 'Points elsewhere'], 'unchecked' => ['plain', 'Not checked']];
    $cert = $check['certificate'];
@endphp
<div class="page-head">
    <div class="flex min-w-0 items-center gap-4">
        <span class="grid h-12 w-12 flex-none place-items-center rounded-[13px] bg-brand-soft text-brand"><x-icon :name="$domain->ssl_status === 'active' ? 'lock' : 'globe'" :size="22" /></span>
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 class="page-title truncate">{{ $domain->name }}</h1>
                <x-badge :tone="\App\Models\Domain::TONES[$domain->status] ?? 'plain'">{{ \App\Models\Domain::STATES[$domain->status] ?? $domain->status }}</x-badge>
            </div>
            <div class="mt-1 text-[13px] soft">{{ $domain->message }}@if (auth()->user()->is_admin && $domain->account) <span class="muted">· {{ $domain->account->name }}</span>@endif</div>
        </div>
    </div>
    <form method="POST" action="{{ route('managed.check', $domain) }}">
        @csrf
        <button type="submit" class="btn btn-secondary" data-loading="Checking…"><x-icon name="refresh-cw" :size="16" /> Check again</button>
    </form>
</div>

@if ($check['agent_error'])
    <x-alert tone="bad" class="mb-5" title="The server agent did not answer.">Some checks are missing. {{ $check['agent_error'] }}</x-alert>
@endif
@unless ($domain->isVerified())
    <x-alert tone="warn" class="mb-5" title="Prove that {{ $domain->name }} is yours">
        Until then it cannot be secured and no website can use an address under it. Connect a Cloudflare token made for this domain only (Cloudflare DNS, below): Cloudflare accepting it is the proof.
        @can('admin', $domain)
            <form method="POST" action="{{ route('managed.verify', $domain) }}" class="mt-3">
                @csrf
                <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="badge-check" :size="14" /> Approve it as the administrator</button>
            </form>
        @endcan
    </x-alert>
@endunless

<div class="card">
    <div class="card-head"><h2>Getting {{ $domain->name }} online</h2><span class="text-xs muted">checked {{ $domain->checked_at?->diffForHumans() }}</span></div>
    <ol class="card-pad grid gap-5">
        <li class="flex gap-4">
            <span @class(['grid h-7 w-7 flex-none place-items-center rounded-full text-[13px] font-semibold', 'bg-[var(--ok-soft)] text-ok' => $onCloudflare, 'bg-brand-soft text-brand' => ! $onCloudflare])>@if ($onCloudflare)<x-icon name="check" :size="15" />@else 1 @endif</span>
            <div class="min-w-0 flex-1">
                <div class="font-medium">On Cloudflare</div>
                @if ($onCloudflare)
                    <p class="mt-1 soft">The domain uses Cloudflare's nameservers{{ $check['nameservers'] !== [] ? ' ('.implode(', ', $check['nameservers']).')' : '' }}.</p>
                @else
                    <p class="mt-1 soft">{{ $domain->status === 'cloudflare_error' ? $domain->message : 'Add the domain to your Cloudflare account, then set its two nameservers at the company where you bought it.' }}</p>
                    @if ($domain->dns_connected && $domain->nameservers)
                        <p class="mt-2 text-[13px]">Cloudflare assigned: @foreach ($domain->nameservers as $ns)<span class="mono chip">{{ $ns }}</span> @endforeach</p>
                    @endif
                    <p class="mt-2 text-xs muted">Nameserver changes can take a few hours to be seen everywhere. Use "Check again" later.</p>
                @endif
            </div>
        </li>
        <li class="flex gap-4">
            <span @class(['grid h-7 w-7 flex-none place-items-center rounded-full text-[13px] font-semibold', 'bg-[var(--ok-soft)] text-ok' => $domain->ssl_status === 'active', 'bg-brand-soft text-brand' => $domain->ssl_status !== 'active'])>@if ($domain->ssl_status === 'active')<x-icon name="check" :size="15" />@else 2 @endif</span>
            <div class="min-w-0 flex-1">
                <div class="font-medium">HTTPS</div>
                @if ($domain->ssl_status === 'active' && $cert)
                    <p class="mt-1 soft">A certificate for <span class="mono">{{ implode(', ', $cert['names']) }}</span>, valid until {{ substr((string) $cert['not_after'], 0, 10) }} ({{ $cert['days_left'] }} days). It renews by itself; the key never leaves this server.</p>
                @elseif ($domain->ssl_status === 'pending')
                    <p class="mt-1 soft">The certificate is being issued. @if ($job)<a href="{{ route('jobs.show', $job) }}">Follow it</a>.@endif</p>
                @else
                    <p class="mt-1 soft">{{ $domain->ssl_status === 'error' ? 'The certificate is missing or expired.' : 'One certificate covers the domain and every first-level address under it (www, shop, api…).' }} Cloudflare must be set to SSL/TLS "Full (strict)".</p>
                    @if ($operate && $domain->isVerified())
                        <form method="POST" action="{{ route('managed.secure', $domain) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="btn btn-primary" data-loading="Starting…" @disabled($domain->suspended_at)><x-icon name="shield-check" :size="16" /> {{ $domain->ssl_status === 'error' ? 'Secure again' : 'Secure with HTTPS' }}</button>
                        </form>
                    @endif
                    @if ($job && $job->status === 'failed')<p class="mt-2 text-[13px] text-bad">The last attempt failed: {{ $job->error }}</p>@endif
                @endif
            </div>
        </li>
        <li class="flex gap-4">
            @php $dnsDone = $check['hostnames'] !== [] && $domain->dns_status === 'ok'; @endphp
            <span @class(['grid h-7 w-7 flex-none place-items-center rounded-full text-[13px] font-semibold', 'bg-[var(--ok-soft)] text-ok' => $dnsDone, 'bg-brand-soft text-brand' => ! $dnsDone])>@if ($dnsDone)<x-icon name="check" :size="15" />@else 3 @endif</span>
            <div class="min-w-0 flex-1">
                <div class="font-medium">Addresses and DNS</div>
                <p class="mt-1 soft">
                    @if ($check['hostnames'] === [])
                        No website uses an address under {{ $domain->name }} yet: add one below.
                    @elseif ($domain->dns_status === 'ok')
                        Every address points at this server.
                    @else
                        Some addresses do not point at this server yet. {{ $domain->dns_connected ? 'Use "Create record" below.' : 'Create the records shown below in Cloudflare, or connect Cloudflare DNS and CloudOps does it for you.' }}
                    @endif
                </p>
            </div>
        </li>
    </ol>
</div>

<div class="section card">
    <div class="card-head"><div><h2>Addresses</h2><p class="mt-1 text-[13px] soft">Each address shows one website. The DNS record each needs: <span class="mono">{{ $publicIp !== '' ? 'A '.$publicIp : 'A this server' }}</span>, proxied.</p></div></div>
    @if ($check['hostnames'] !== [])
        <div class="table-wrap md:overflow-visible">
            <table class="table">
                <thead><tr><th>Address</th><th class="hidden sm:table-cell">Website</th><th>DNS</th><th class="hidden md:table-cell">Found</th><th class="hidden sm:table-cell">HTTPS</th><th class="w-10"></th></tr></thead>
                <tbody>
                @foreach ($check['hostnames'] as $h)
                    @php [$tone, $label] = $dnsLabels[$h['status']] ?? ['plain', $h['status']]; @endphp
                    <tr>
                        <td class="max-w-[200px] break-words sm:max-w-none"><a class="font-medium" href="{{ ($h['https'] ? 'https' : 'http') }}://{{ $h['hostname'] }}/" rel="noreferrer" target="_blank">{{ $h['hostname'] }}</a>
                            <div class="mono text-xs muted">{{ $h['name'] }}</div>
                            <div class="mt-0.5 text-xs soft sm:hidden">{{ $h['website'] ?? '—' }} · {{ $h['https'] ? 'HTTPS' : 'HTTP only' }}</div>
                        </td>
                        <td class="hidden sm:table-cell">@if ($h['slug'])<a href="{{ route('applications.show', $h['slug']) }}">{{ $h['website'] }}</a>@else<span class="muted">another hosting account</span>@endif</td>
                        <td><x-badge :tone="$tone">{{ $label }}</x-badge></td>
                        <td class="hidden text-[13px] soft md:table-cell">{{ $h['current'] === [] ? 'nothing' : implode(', ', $h['current']) }}</td>
                        <td class="hidden sm:table-cell">@if ($h['https'])<x-badge tone="ok">HTTPS</x-badge>@else<x-badge>HTTP only</x-badge>@endif</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($operate)
                                @if ($domain->dns_connected && in_array($h['status'], ['missing', 'elsewhere'], true))
                                    <form method="POST" action="{{ route('managed.records.set', $domain) }}" class="inline">
                                        @csrf
                                        <input type="hidden" name="hostname" value="{{ $h['hostname'] }}">
                                        <button type="submit" class="btn btn-secondary btn-sm" data-loading="Creating…">Create record</button>
                                    </form>
                                @endif
                                @if ($websites->count() > 1 && $h['slug'])
                                    <details class="menu inline-block">
                                        <summary class="btn btn-ghost btn-sm btn-icon" aria-label="Move {{ $h['hostname'] }}"><x-icon name="arrow-right-left" :size="14" /></summary>
                                        <form method="POST" action="{{ route('managed.hostnames.move', $domain) }}" class="menu-list gap-2 p-3">
                                            @csrf
                                            <input type="hidden" name="hostname" value="{{ $h['hostname'] }}">
                                            <label class="label" for="move-{{ $loop->index }}">Show another website</label>
                                            <select class="select" id="move-{{ $loop->index }}" name="website">
                                                @foreach ($websites as $w)@if ($w->slug !== $h['slug'])<option value="{{ $w->slug }}">{{ $w->label() }}</option>@endif @endforeach
                                            </select>
                                            <button type="submit" class="btn btn-primary btn-sm">Move</button>
                                        </form>
                                    </details>
                                @endif
                                @if ($h['slug'])
                                    <form method="POST" action="{{ route('managed.hostnames.remove', $domain) }}" class="inline" data-confirm="{{ $h['hostname'] }} stops showing {{ $h['website'] }} right away." data-confirm-title="Remove {{ $h['hostname'] }}?" data-confirm-label="Remove" data-confirm-danger>
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="hostname" value="{{ $h['hostname'] }}">
                                        <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Remove {{ $h['hostname'] }}"><x-icon name="trash-2" :size="14" /></button>
                                    </form>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($operate && ($domain->isVerified() || auth()->user()->is_admin))
        @if ($websites->isEmpty())
            <div class="card-foot justify-start text-[13px] soft">Create a website in this domain's hosting account to give it an address here.</div>
        @else
            <form method="POST" action="{{ route('managed.hostnames.add', $domain) }}" class="card-foot flex-wrap justify-start gap-2">
                @csrf
                <div class="flex min-w-[220px] flex-1 items-center gap-1.5">
                    <label class="sr-only" for="label">Address</label>
                    <input class="input mono" id="label" name="label" value="{{ old('label') }}" placeholder="www (empty: {{ $domain->name }})" maxlength="200" autocapitalize="off" spellcheck="false">
                    <span class="mono whitespace-nowrap text-[13px] soft">.{{ $domain->name }}</span>
                </div>
                <label class="sr-only" for="website">Website</label>
                <select class="select w-auto" id="website" name="website">
                    @foreach ($websites as $w)<option value="{{ $w->slug }}" @selected(old('website') === $w->slug)>{{ $w->label() }}</option>@endforeach
                </select>
                <button type="submit" class="btn btn-primary" data-loading="Adding…" @disabled($domain->suspended_at)><x-icon name="plus" :size="16" /> Add address</button>
            </form>
        @endif
    @endif
</div>

<div class="section grid gap-5 lg:grid-cols-3">
    <div class="card self-start lg:col-span-2">
        <div class="card-head">
            <div><h2>DNS records</h2><p class="mt-1 text-[13px] soft">{{ $domain->dns_connected ? 'As Cloudflare holds them now. CloudOps changes only the records it created.' : 'Connect Cloudflare DNS to see every record here.' }}</p></div>
            @if ($domain->dns_connected)<span class="chip"><x-icon name="link" :size="12" /> Connected</span>@endif
        </div>
        @if ($check['records'] !== null)
            @if ($check['records'] === [])
                <div class="card-pad text-[13px] soft">No record yet.</div>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Type</th><th>Name</th><th>Content</th><th class="hidden md:table-cell">Proxy</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($check['records'] as $r)
                            <tr>
                                <td class="mono text-[13px]">{{ $r['type'] }}</td>
                                <td class="mono text-[13px]">{{ $domain->relative($r['name']) }}</td>
                                <td class="max-w-[260px] truncate mono text-[13px] soft" title="{{ $r['content'] }}">{{ $r['content'] }}</td>
                                <td class="hidden md:table-cell">@if (in_array($r['type'], ['A', 'AAAA', 'CNAME'], true))<span @class(['text-xs', 'text-brand' => $r['proxied'], 'muted' => ! $r['proxied']])>{{ $r['proxied'] ? 'Proxied' : 'DNS only' }}</span>@endif</td>
                                <td class="whitespace-nowrap text-right">
                                    @if ($r['managed'])
                                        <x-badge tone="brand">CloudOps</x-badge>
                                        @if ($operate)
                                            <form method="POST" action="{{ route('managed.records.delete', $domain) }}" class="inline" data-confirm="This {{ $r['type'] }} record of {{ $r['name'] }} is deleted at Cloudflare." data-confirm-title="Delete the record?" data-confirm-label="Delete" data-confirm-danger>
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="id" value="{{ $r['id'] }}">
                                                <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Delete the {{ $r['type'] }} record of {{ $r['name'] }}"><x-icon name="trash-2" :size="14" /></button>
                                            </form>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @elseif ($check['hostnames'] !== [])
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Name</th><th>Expected</th><th>Found</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($check['hostnames'] as $h)
                        @php [$tone, $label] = $dnsLabels[$h['status']] ?? ['plain', $h['status']]; @endphp
                        <tr>
                            <td class="mono text-[13px]">{{ $h['name'] }}</td>
                            <td class="mono text-[13px]">{{ $h['expected'] }}</td>
                            <td class="text-[13px] soft">{{ $h['current'] === [] ? 'nothing' : implode(', ', $h['current']) }}</td>
                            <td><x-badge :tone="$tone">{{ $label }}</x-badge></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-foot justify-start text-xs muted">A proxied record shows Cloudflare's addresses, not this server's: that is expected.</div>
        @else
            <div class="card-pad text-[13px] soft">Records appear here once a website has an address under {{ $domain->name }}.</div>
        @endif
    </div>

    <div class="grid content-start gap-5">
        <div class="card">
            <div class="card-head"><h2>Cloudflare DNS</h2></div>
            @if (! $check['dns_supported'])
                <div class="card-pad text-[13px] soft">Managing DNS records needs agent 0.13 or later on the server. Until then, create the records in Cloudflare.</div>
            @elseif ($domain->dns_connected)
                <div class="card-pad grid gap-3 text-[13px] soft">
                    <p>CloudOps holds a Cloudflare token for <span class="mono">{{ $domain->name }}</span> only. It creates the records of new addresses, and never changes a record it did not create.</p>
                    @if ($owner)
                        <form method="POST" action="{{ route('managed.dns.disconnect', $domain) }}" data-confirm="CloudOps forgets the token. The records stay as they are." data-confirm-title="Disconnect Cloudflare DNS?" data-confirm-label="Disconnect">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="unlink" :size="14" /> Disconnect</button>
                        </form>
                    @endif
                </div>
            @elseif ($owner)
                <form method="POST" action="{{ route('managed.dns.connect', $domain) }}" class="card-pad grid gap-3" autocomplete="off">
                    @csrf
                    <ol class="grid gap-1.5 pl-5 text-[13px] soft list-decimal">
                        <li>In Cloudflare: My Profile → API Tokens → Create Token.</li>
                        <li>Use the template <strong class="text-ink">Edit zone DNS</strong>.</li>
                        <li>Zone Resources: Include → Specific zone → <span class="mono">{{ $domain->name }}</span>. Nothing else.</li>
                        <li>Create it, copy it, and paste it here.</li>
                    </ol>
                    <div class="field">
                        <label class="label" for="token">API token</label>
                        <input @class(['input mono', 'input-error' => $errors->has('token')]) id="token" name="token" type="password" required minlength="20" maxlength="200" autocomplete="off" spellcheck="false">
                        <span class="help">Kept on the server only, readable by root. It is never shown again. A token that reaches other domains is refused.</span>
                    </div>
                    <button type="submit" class="btn btn-primary" data-loading="Checking the token…"><x-icon name="link" :size="15" /> Connect</button>
                </form>
            @else
                <div class="card-pad text-[13px] soft">The owner of this domain's hosting account can connect Cloudflare DNS, so that CloudOps creates the records for you.</div>
            @endif
        </div>

        @if ($owner || auth()->user()->is_admin)
            <div class="card card-danger">
                <div class="card-head"><h2>Manage</h2></div>
                <div class="card-pad grid gap-4">
                    @can('admin', $domain)
                        <form method="POST" action="{{ route('managed.suspend', $domain) }}">
                            @csrf
                            <button type="submit" class="btn btn-secondary btn-sm w-full"><x-icon name="pause" :size="14" /> {{ $domain->suspended_at ? 'Resume the domain' : 'Suspend the domain' }}</button>
                        </form>
                    @endcan
                    @if ($owner)
                        <form method="POST" action="{{ route('managed.destroy', $domain) }}" class="grid gap-2" data-confirm="CloudOps stops managing {{ $domain->name }}: its certificate is removed and its token forgotten. Its records at Cloudflare stay." data-confirm-title="Stop managing {{ $domain->name }}?" data-confirm-label="Stop managing" data-confirm-danger>
                            @csrf
                            @method('DELETE')
                            <label class="label" for="confirm">Type <span class="mono">{{ $domain->name }}</span> to stop managing it</label>
                            <input class="input" id="confirm" name="confirm" required autocomplete="off">
                            <button type="submit" class="btn btn-danger btn-sm">Stop managing</button>
                        </form>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
