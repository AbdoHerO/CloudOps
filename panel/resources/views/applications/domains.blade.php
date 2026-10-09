@extends('layouts.app')
@section('title', $application->label().' domains')
@section('content')
@include('applications._header')

@php
    $dnsLabels = [
        'ok' => ['Correct', 'points here', 'ok'],
        'cloudflare' => ['Correct', 'proxied by Cloudflare', 'ok'],
        'elsewhere' => ['Incorrect', 'points elsewhere', 'bad'],
        'missing' => ['Pending', 'no A record yet', 'warn'],
        'unchecked' => ['Pending', 'resolves, server IP not configured', 'warn'],
    ];
    $ip = $publicIp !== '' ? $publicIp : "this server's public IPv4 address";
@endphp

<div class="card">
    <div class="card-head">
        <div>
            <h2>Domains of this website</h2>
            <p class="mt-1 text-[13px] soft">The first one is the main address. Visitors reach the website on every domain listed here.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Domain</th><th>DNS</th><th>HTTPS</th><th class="text-right">Actions</th></tr></thead>
            <tbody>
            @foreach ($hostnames as $i => $hostname)
                @php [$dnsWord, $dnsDetail, $dnsTone] = $dnsLabels[$checks[$hostname]['status']]; @endphp
                <tr>
                    <td>
                        <div class="flex items-center gap-2">
                            <a class="font-medium" href="{{ isset($tls[$hostname]) ? 'https' : 'http' }}://{{ $hostname }}/" rel="noreferrer" target="_blank">{{ $hostname }}</a>
                            @if ($i === 0)<x-badge tone="brand" class="badge-plain">primary</x-badge>@endif
                        </div>
                    </td>
                    <td>
                        <x-badge :tone="$dnsTone">{{ $dnsWord }}</x-badge>
                        <div class="mt-1 text-xs muted">{{ $dnsDetail }}@if ($checks[$hostname]['addresses'] !== []) · <span class="mono">{{ implode(', ', $checks[$hostname]['addresses']) }}</span>@endif</div>
                    </td>
                    <td>
                        @if (isset($tls[$hostname]))
                            @php $cert = (string) ($tls[$hostname]['certificate'] ?? ''); @endphp
                            <x-badge tone="ok">HTTPS</x-badge>
                            <div class="mt-1 text-xs muted">{{ str_starts_with($cert, 'zone-') ? '*.'.substr($cert, 5).' certificate' : 'own certificate' }}, until {{ substr((string) $tls[$hostname]['not_after'], 0, 10) }}</div>
                        @elseif (($https[$hostname]['status'] ?? '') === 'pending')
                            <div class="flex flex-wrap items-center gap-2">
                                <x-badge tone="warn">HTTPS pending</x-badge>
                                @can('operate', $application)
                                <form method="POST" action="{{ route('certificates.store', $application) }}">
                                    @csrf
                                    <input type="hidden" name="hostname" value="{{ $hostname }}">
                                    <button type="submit" class="btn btn-secondary btn-sm" data-loading="Securing…">Enable now</button>
                                </form>
                                @endcan
                            </div>
                        @else
                            <x-badge>HTTP only</x-badge>
                            <div class="mt-1 text-xs muted">not under a managed domain</div>
                        @endif
                    </td>
                    <td>
                        @if ($i !== 0)
                            <div class="flex justify-end gap-2">
                                @can('operate', $application)
                                <form method="POST" action="{{ route('domains.primary', $application) }}">
                                    @csrf
                                    <input type="hidden" name="hostname" value="{{ $hostname }}">
                                    <button type="submit" class="btn btn-ghost btn-sm">Make primary</button>
                                </form>
                                @endcan
                                @can('operate', $application)
                                <form method="POST" action="{{ route('domains.destroy', $application) }}" data-confirm="{{ $hostname }} stops showing this website right away." data-confirm-title="Remove {{ $hostname }}?" data-confirm-label="Remove" data-confirm-danger>
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="hostname" value="{{ $hostname }}">
                                    <button type="submit" class="btn btn-danger-soft btn-sm" aria-label="Remove {{ $hostname }}"><x-icon name="trash-2" :size="14" /></button>
                                </form>
                                @endcan
                            </div>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @can('operate', $application)
    <form method="POST" action="{{ route('domains.store', $application) }}" class="card-foot justify-start">
        @csrf
        <label for="hostname" class="sr-only">Add a domain</label>
        <input class="input max-w-sm" id="hostname" name="hostname" value="{{ old('hostname') }}" required placeholder="www.{{ $hostnames[0] ?? 'example.com' }}" maxlength="253">
        <button type="submit" class="btn btn-primary" data-loading="Adding…"><x-icon name="plus" :size="16" /> Add domain</button>
        <span class="text-xs muted">Refused if anything else on this server already uses it. The previous setup keeps working if the change cannot be applied.</span>
    </form>
    @endcan
</div>

<div class="section card">
    <div class="card-head">
        <div>
            <h2>Point your domains to this server</h2>
            <p class="mt-1 text-[13px] soft">At your DNS provider (Cloudflare or any other), create one <strong>A record</strong> per domain. CloudOps checks it for you.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Domain</th><th>Type</th><th>Name</th><th>Value</th><th>TTL</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($hostnames as $hostname)
                @php $rec = \App\Domains\DnsCheck::record($hostname); [$dnsWord, , $dnsTone] = $dnsLabels[$checks[$hostname]['status']]; @endphp
                <tr>
                    <td class="font-medium">{{ $hostname }}</td>
                    <td class="mono">A</td>
                    <td class="mono">{{ $rec['name'] }} <span class="muted">in {{ $rec['zone'] }}</span></td>
                    <td>
                        <span class="inline-flex items-center gap-2">
                            <span class="mono">{{ $ip }}</span>
                            @if ($publicIp !== '')<button type="button" class="btn btn-ghost btn-sm btn-icon" data-copy="{{ $publicIp }}" aria-label="Copy the address"><x-icon name="copy" :size="14" /></button>@endif
                        </span>
                    </td>
                    <td class="soft">auto</td>
                    <td><x-badge :tone="$dnsTone">{{ $dnsWord }}</x-badge></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="card-foot justify-start text-[13px] soft">
        <x-icon name="info" :size="15" />
        With Cloudflare, keep the record proxied (orange cloud): "proxied by Cloudflare" counts as correct. DNS changes can take a few minutes to appear.
        @if ($publicIp === '') Set <span class="mono">CLOUDOPS_PUBLIC_IP</span> in the panel's .env to check that each record points here.@endif
    </div>
</div>

<x-alert tone="info" class="section" title="HTTPS is automatic.">A domain under a <a href="{{ route('https.index') }}">managed domain</a> is secured as soon as it is added, and its certificate renews by itself. Other domains stay on HTTP.</x-alert>
@endsection
