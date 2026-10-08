@extends('layouts.app')
@section('title', 'HTTPS')
@section('content')
<h1>HTTPS</h1>
@if ($agentError)
    <p class="bad">The agent did not answer: {{ $agentError }}</p>
@endif

@if ($status)
<section class="card">
    <h2>Managed domains</h2>
    <p class="muted">A managed domain gets one Cloudflare Origin CA certificate for the domain and every first-level subdomain (<span class="mono">example.com</span> and <span class="mono">*.example.com</span>). Every application hostname under it is then served over HTTPS as soon as it is added; a deeper name (<span class="mono">a.b.example.com</span>) gets a certificate of its own automatically. The private keys are made on this server and never leave it.</p>
    @if ($status['token'] !== 'ok')
        <p class="warn">CloudOps' Cloudflare token is {{ $status['token'] === 'missing' ? 'not on the server' : 'not usable' }} (<span class="mono">/etc/cloudops/cloudflare-token</span>, root 0600): no certificate can be issued or renewed.</p>
    @endif
    @if (count($status['zones']) > 0)
        <p>@foreach ($status['zones'] as $z)<span class="pill good mono">{{ $z }}</span> @endforeach</p>
    @else
        <p class="muted">No managed domain yet.</p>
    @endif
    <form method="POST" action="{{ route('https.zones.store') }}" class="inline spaced">
        @csrf
        <label for="zone">Add a managed domain</label>
        <input id="zone" name="zone" value="{{ old('zone') }}" required placeholder="example.com" maxlength="253">
        <button type="submit" class="small">Add</button>
    </form>
    <p class="muted">The domain must be a Cloudflare zone the CloudOps token may issue certificates for (SSL and Certificates: Edit), with its hostnames proxied (orange cloud) and SSL/TLS on Full (strict).</p>
</section>

<section class="card">
    <h2>Certificates
        <form method="POST" action="{{ route('https.renew') }}" class="inline">@csrf<button type="submit" class="small secondary">Check and renew now</button></form>
    </h2>
    <p class="muted">Each certificate is valid {{ $status['validity_days'] }} days and renewed automatically {{ $status['renew_before_days'] }} days before it ends (daily check, <span class="mono">cloudops-tls-renew.timer</span>). A renewed certificate is tested with <span class="mono">nginx -t</span> before it is used; if it is refused, the previous one keeps serving.</p>
    @if (count($status['certificates']) === 0)
        <p class="muted">No certificate yet.</p>
    @else
        <table>
            <thead><tr><th>Certificate</th><th>Covers</th><th>Valid until</th><th>Days left</th><th>Status</th><th>In use</th></tr></thead>
            <tbody>
            @foreach ($status['certificates'] as $c)
                <tr>
                    <td class="mono">{{ $c['name'] }}</td>
                    <td class="mono">{{ implode(', ', $c['names']) }}</td>
                    <td>{{ substr($c['not_after'], 0, 10) }}</td>
                    <td>{{ $c['days_left'] }}</td>
                    <td><span @class(['pill', 'good' => $c['status'] === 'valid', 'wait' => $c['status'] === 'renewal_due', 'bad' => $c['status'] === 'expired'])>{{ str_replace('_', ' ', $c['status']) }}</span></td>
                    <td>{{ $c['in_use'] ? 'yes' : 'no' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</section>

<section class="card">
    <h2>Application hostnames</h2>
    @if (count($status['hostnames']) === 0)
        <p class="muted">No application yet.</p>
    @else
        <table>
            <thead><tr><th>Hostname</th><th>Application</th><th>HTTPS</th></tr></thead>
            <tbody>
            @foreach ($status['hostnames'] as $h)
                <tr>
                    <td class="mono">{{ $h['hostname'] }}</td>
                    <td><a href="{{ route('domains.index', $h['slug']) }}">{{ $h['slug'] }}</a></td>
                    <td>
                        @if ($h['status'] === 'https')
                            <span class="pill good">HTTPS</span> <span class="muted mono">{{ $h['certificate'] }}</span>
                        @elseif ($h['status'] === 'pending')
                            <span class="pill wait">pending</span> <span class="muted">under {{ $h['zone'] }}; the next check issues its certificate</span>
                        @else
                            <span class="pill">HTTP only</span> <span class="muted">not under a managed domain</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</section>

@if ($status['last_run'])
<section class="card">
    <h2>Last check <span class="muted">{{ str_replace('T', ' ', substr($status['last_run']['at'], 0, 16)) }} UTC, by {{ $status['last_run']['trigger'] }}</span>
        @if ($status['last_run']['failed'] > 0)<span class="pill bad">{{ $status['last_run']['failed'] }} failed</span>@else<span class="pill good">ok</span>@endif
    </h2>
    <table>
        <tbody>
        @foreach ($status['last_run']['results'] as $r)
            <tr>
                <td class="mono">{{ $r['certificate'] ?? ($r['application'] ?? '') }}</td>
                <td><span @class(['pill', 'good' => in_array($r['action'], ['valid', 'issued', 'renewed', 'site_updated'], true), 'bad' => in_array($r['action'], ['failed', 'site_failed'], true)])>{{ str_replace('_', ' ', $r['action']) }}</span></td>
                <td class="muted">{{ $r['detail'] ?? '' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted">Every run is also in <span class="mono">/var/log/cloudops/tls.log</span> on the server (names, dates and outcomes only).</p>
</section>
@endif
@endif
@endsection
