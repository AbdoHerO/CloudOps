@extends('layouts.app')
@section('title', 'Domains & SSL')
@section('content')
<x-page-head title="Domains & SSL" subtitle="Domains you manage get HTTPS for every website under them, renewed automatically.">
    @if ($status && auth()->user()->is_admin)
        <form method="POST" action="{{ route('https.renew') }}">
            @csrf
            <button type="submit" class="btn btn-secondary" data-loading="Checking…"><x-icon name="refresh-cw" :size="16" /> Check and renew now</button>
        </form>
    @endif
</x-page-head>

@if ($agentError)
    <x-alert tone="bad" class="mb-5" title="The server agent did not answer.">{{ $agentError }}</x-alert>
@endif

@if ($status)
    @php
        $certs = collect($status['certificates'])->keyBy('name');
        $byZone = collect($status['hostnames'])->groupBy(fn ($h) => $h['zone'] ?? '');
    @endphp

    @if ($status['token'] !== 'ok' && auth()->user()->is_admin)
        <x-alert tone="warn" class="mb-5" title="Certificates cannot be issued or renewed right now.">CloudOps' Cloudflare token is {{ $status['token'] === 'missing' ? 'not on the server' : 'not usable' }}. Existing certificates keep working until they expire.</x-alert>
    @endif

    <div class="grid gap-5 lg:grid-cols-3">
        <div class="grid content-start gap-5 lg:col-span-2">
            @forelse ($status['zones'] as $zone)
                @php
                    $cert = $certs->get('zone-'.$zone);
                    $hosts = $byZone->get($zone, collect());
                @endphp
                <div class="card">
                    <div class="card-head">
                        <div class="flex items-center gap-3">
                            <span class="grid h-10 w-10 place-items-center rounded-[11px] bg-brand-soft text-brand"><x-icon name="globe" :size="19" /></span>
                            <div>
                                <h2 class="text-base">{{ $zone }}</h2>
                                <p class="text-[13px] soft">{{ $zone }} and every <span class="mono">*.{{ $zone }}</span> address</p>
                            </div>
                        </div>
                        @if ($cert)
                            <x-status :value="$cert['status']" />
                        @else
                            <x-badge tone="warn">No certificate</x-badge>
                        @endif
                    </div>
                    <div class="card-pad grid gap-4">
                        @if ($cert)
                            <div class="grid gap-3 sm:grid-cols-3">
                                <div><div class="text-xs muted">Valid until</div><div class="font-medium">{{ substr($cert['not_after'], 0, 10) }}</div></div>
                                <div><div class="text-xs muted">Days left</div><div class="font-medium">{{ $cert['days_left'] }}</div></div>
                                <div><div class="text-xs muted">Renews</div><div class="font-medium">automatically, {{ $status['renew_before_days'] }} days before</div></div>
                            </div>
                            <progress @class(['meter', 'meter-warn' => $cert['days_left'] <= $status['renew_before_days'], 'meter-bad' => $cert['days_left'] <= 7]) max="{{ $status['validity_days'] }}" value="{{ max(0, $cert['days_left']) }}" aria-label="Certificate time left"></progress>
                        @endif
                        <div>
                            <div class="mb-2 text-xs font-medium uppercase tracking-wide muted">Websites on this domain</div>
                            @if ($hosts->isEmpty())
                                <p class="text-[13px] soft">None yet. A website created with an address under {{ $zone }} is secured immediately. Until then, visitors of {{ $zone }} see a "Coming soon" page.</p>
                            @else
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($hosts as $h)
                                        <a href="{{ route('domains.index', $h['slug']) }}" class="chip hover:text-ink">
                                            <x-icon :name="$h['status'] === 'https' ? 'lock' : 'clock'" :size="13" /> {{ $h['hostname'] }}@if ($h['status'] !== 'https') · HTTPS pending @endif
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="card">
                    @can('admin')
                        <x-empty icon="globe" title="No managed domain yet">Add a domain you own on Cloudflare: every website under it gets HTTPS automatically.</x-empty>
                    @else
                        <x-empty icon="globe" title="No managed domain covers your websites">The server's administrator secures domains; your websites under them get HTTPS automatically.</x-empty>
                    @endcan
                </div>
            @endforelse

            @php $others = $byZone->get('', collect()); @endphp
            @if ($others->isNotEmpty())
                <div class="card">
                    <div class="card-head"><div><h2>Other addresses</h2><p class="mt-1 text-[13px] soft">Not under a managed domain: served over HTTP only.</p></div></div>
                    <div class="divide">
                        @foreach ($others as $h)
                            <div class="flex items-center justify-between gap-3 px-[22px] py-3">
                                <span class="font-medium">{{ $h['hostname'] }}</span>
                                <a href="{{ route('domains.index', $h['slug']) }}" class="text-[13px]">{{ $h['slug'] }}</a>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <div class="grid content-start gap-5">
            @can('admin')
            <div class="card">
                <div class="card-head"><h2>Add a domain</h2></div>
                <form method="POST" action="{{ route('https.zones.store') }}" class="card-pad grid gap-4">
                    @csrf
                    <div class="field">
                        <label class="label" for="zone">Domain</label>
                        <input @class(['input', 'input-error' => $errors->has('zone')]) id="zone" name="zone" value="{{ old('zone') }}" required placeholder="example.com" maxlength="253" autocapitalize="off" spellcheck="false">
                        <span class="help">A domain on your Cloudflare account, with its records proxied (orange cloud) and SSL/TLS set to Full (strict).</span>
                    </div>
                    <button type="submit" class="btn btn-primary" data-loading="Securing…"><x-icon name="shield-check" :size="16" /> Add and secure</button>
                </form>
            </div>
            @endcan
            <div class="card card-pad grid gap-3 text-[13px] soft">
                <div class="flex gap-2.5"><x-icon name="lock" :size="16" class="mt-0.5 flex-none text-brand" /><span>Private keys are created on this server and never leave it.</span></div>
                <div class="flex gap-2.5"><x-icon name="refresh-cw" :size="16" class="mt-0.5 flex-none text-brand" /><span>Certificates last {{ $status['validity_days'] }} days and renew by themselves; a renewed certificate is tested before use and the previous one keeps serving if it is refused.</span></div>
                <div class="flex gap-2.5"><x-icon name="layers" :size="16" class="mt-0.5 flex-none text-brand" /><span>Deeper addresses (<span class="mono">a.b.example.com</span>) get a certificate of their own automatically.</span></div>
            </div>
        </div>
    </div>

    @if (count($status['certificates']) > 0)
        <div class="section card">
            <div class="card-head"><h2>Certificates</h2><span class="text-xs muted">{{ count($status['certificates']) }} on the server</span></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Certificate</th><th>Covers</th><th>Valid until</th><th>Status</th><th>In use</th></tr></thead>
                    <tbody>
                    @foreach ($status['certificates'] as $c)
                        <tr>
                            <td class="mono text-[13px]">{{ $c['name'] }}</td>
                            <td class="text-[13px] soft">{{ implode(', ', $c['names']) }}</td>
                            <td>{{ substr($c['not_after'], 0, 10) }} <span class="text-xs muted">· {{ $c['days_left'] }} days</span></td>
                            <td><x-status :value="$c['status']" /></td>
                            <td>@if ($c['in_use'])<x-badge tone="ok">In use</x-badge>@else<span class="muted">No</span>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($status['last_run'])
        <details class="section card">
            <summary class="card-head cursor-pointer list-none">
                <div class="flex flex-wrap items-center gap-2.5">
                    <h2>Last check</h2>
                    @if ($status['last_run']['failed'] > 0)<x-badge tone="bad">{{ $status['last_run']['failed'] }} failed</x-badge>@else<x-badge tone="ok">All good</x-badge>@endif
                    <span class="text-xs muted">{{ \Illuminate\Support\Carbon::parse($status['last_run']['at'])->diffForHumans() }} · {{ $status['last_run']['trigger'] }}</span>
                </div>
                <x-icon name="chevron-down" :size="15" class="muted" />
            </summary>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                    @foreach ($status['last_run']['results'] as $r)
                        @php $tone = in_array($r['action'], ['failed', 'site_failed'], true) ? 'bad' : (in_array($r['action'], ['valid', 'issued', 'renewed', 'site_updated'], true) ? 'ok' : 'plain'); @endphp
                        <tr>
                            <td class="mono text-[13px]">{{ $r['certificate'] ?? ($r['application'] ?? '') }}</td>
                            <td><x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $r['action'])) }}</x-badge></td>
                            <td class="text-[13px] soft">{{ $r['detail'] ?? '' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
@endif
@endsection
