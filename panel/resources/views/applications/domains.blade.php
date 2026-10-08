@extends('layouts.app')
@section('title', $application->label().' domains')
@section('content')
@include('applications._header')

@php
    $dnsLabels = [
        'ok' => ['Correct: points here', 'good'],
        'cloudflare' => ['Correct: proxied by Cloudflare', 'good'],
        'elsewhere' => ['Incorrect: points elsewhere', 'bad'],
        'missing' => ['Pending: no A record yet', 'wait'],
        'unchecked' => ['Pending: resolves, server IP not configured', 'wait'],
    ];
@endphp

<section class="card">
    <h2>Domains</h2>
    <table>
        <thead><tr><th>Hostname</th><th></th><th>DNS</th><th>HTTPS</th><th></th></tr></thead>
        <tbody>
        @foreach ($hostnames as $i => $hostname)
            @php [$dnsText, $dnsClass] = $dnsLabels[$checks[$hostname]['status']]; @endphp
            <tr>
                <td class="mono"><a href="http://{{ $hostname }}/" rel="noreferrer">{{ $hostname }}</a></td>
                <td>@if ($i === 0)<span class="pill good">primary</span>@endif</td>
                <td><span @class(['pill', $dnsClass])>{{ $dnsText }}</span>
                    @if ($checks[$hostname]['addresses'] !== [])<span class="muted mono">{{ implode(', ', $checks[$hostname]['addresses']) }}</span>@endif</td>
                <td>
                    @if (isset($tls[$hostname]))
                        <span class="pill good">HTTPS</span> <span class="muted">{{ $tls[$hostname]['method'] }}, until {{ substr((string) $tls[$hostname]['not_after'], 0, 10) }}</span>
                    @else
                        <span class="pill">HTTP only</span>
                    @endif
                </td>
                <td class="actions">
                    @if ($i !== 0)
                        <form method="POST" action="{{ route('domains.primary', $application) }}">
                            @csrf
                            <input type="hidden" name="hostname" value="{{ $hostname }}">
                            <button type="submit" class="small secondary">Make primary</button>
                        </form>
                        <form method="POST" action="{{ route('domains.destroy', $application) }}">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="hostname" value="{{ $hostname }}">
                            <button type="submit" class="small danger">Remove</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <form method="POST" action="{{ route('domains.store', $application) }}" class="inline spaced">
        @csrf
        <label for="hostname">Add a domain</label>
        <input id="hostname" name="hostname" value="{{ old('hostname') }}" required placeholder="www.{{ $hostnames[0] ?? 'example.com' }}" maxlength="253">
        <button type="submit" class="small">Add</button>
    </form>
    <p class="muted">A domain that anything else on this server already serves (CloudForge, another application, any other Nginx site) is refused. Nginx's configuration is tested before it is applied; on a failed test the previous domains keep being served.</p>
</section>

<section class="card">
    <h2>DNS instructions</h2>
    <p>DNS provider: any (Cloudflare optional; CloudOps does not change DNS records). At the provider of each domain, create an <strong>A record</strong>:</p>
    <table>
        <thead><tr><th>Domain</th><th>Type</th><th>Name</th><th>Value</th><th>TTL</th><th>Status</th></tr></thead>
        <tbody>
        @foreach ($hostnames as $hostname)
            @php $rec = \App\Domains\DnsCheck::record($hostname); [$dnsText, $dnsClass] = $dnsLabels[$checks[$hostname]['status']]; @endphp
            <tr>
                <td class="mono">{{ $hostname }}</td>
                <td class="mono">A</td>
                <td class="mono">{{ $rec['name'] }} <span class="muted">in {{ $rec['zone'] }}</span></td>
                <td class="mono">{{ $publicIp !== '' ? $publicIp : "this server's public IPv4 address" }}</td>
                <td class="muted">auto / 300</td>
                <td><span @class(['pill', $dnsClass])>{{ explode(':', $dnsText)[0] }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted">
        With Cloudflare, a proxied record (orange cloud) resolves to Cloudflare's addresses: "proxied by Cloudflare" is expected.
        @if ($publicIp === '')
            Set <span class="mono">CLOUDOPS_PUBLIC_IP</span> in the panel's .env to check that each record points here.
        @endif
        DNS changes can take a few minutes to appear.
    </p>
    <p class="warn">HTTPS is not served yet: port 443 stays closed until the domain and Cloudflare are set up (owner actions, Phase 8). Until then the sites answer on HTTP only.</p>
</section>

@if (count($hostnames) > 0)
<section class="card">
    <h2>Certificates</h2>
    <p class="muted">A Cloudflare Origin CA certificate for a hostname proxied through Cloudflare (zone on Full (strict)). The key is made on this server. It needs CloudOps' own Cloudflare token and port 443 opened through CloudForge.</p>
    <div class="actions">
        @foreach ($hostnames as $hostname)
            @if (! isset($tls[$hostname]))
                <form method="POST" action="{{ route('certificates.store', $application) }}">
                    @csrf
                    <input type="hidden" name="hostname" value="{{ $hostname }}">
                    <button type="submit" class="small secondary">Issue a certificate for {{ $hostname }}</button>
                </form>
            @endif
        @endforeach
    </div>
</section>
@endif
@endsection
