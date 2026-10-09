<?php

declare(strict_types=1);

namespace App\Domains;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Domain;
use App\Models\HostingJob;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Checks a managed domain now and records its state (M4): whether it is on Cloudflare
 * (nameservers), whether CloudOps holds a DNS token for it, whether its certificate is in place,
 * and whether every website hostname under it points at this server. The page shows, for each
 * hostname, the record expected, the record found and what to do.
 */
final class DomainChecker
{
    /** @var Closure(string): list<string> */
    private Closure $nameservers;

    /**
     * @param  (Closure(string): list<string>)|null  $nameservers  domain to NS hostnames (tests)
     */
    public function __construct(private readonly Agent $agent, private readonly DnsCheck $dns, ?Closure $nameservers = null)
    {
        $this->nameservers = $nameservers ?? static function (string $domain): array {
            $records = @dns_get_record($domain, DNS_NS);
            if (! is_array($records)) {
                return [];
            }

            return array_values(array_filter(array_map(static fn (array $r): string => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), $records)));
        };
    }

    /**
     * @return array{nameservers: list<string>, records: ?list<array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}>, hostnames: list<array{hostname: string, name: string, website: ?string, slug: ?string, expected: string, current: list<string>, status: string, https: bool}>, certificate: ?array<string, mixed>, dns_supported: bool, agent_error: ?string}
     */
    public function check(Domain $domain): array
    {
        $publicIp = (string) config('cloudops.server.public_ip', '');
        $agentError = null;
        $tls = null;
        try {
            $tls = $this->agent->tlsStatus();
        } catch (AgentError $e) {
            $agentError = $e->getMessage();
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        // DNS through Cloudflare, when the agent knows it (0.13+) and a token is connected.
        $dnsSupported = true;
        $zone = null;
        $records = null;
        try {
            $zone = $this->agent->dnsStatus([$domain->name])[0] ?? null;
            if (($zone['token'] ?? null) === 'ok') {
                $records = $this->agent->dnsRecords($domain->name);
            }
        } catch (AgentError $e) {
            $dnsSupported = $e->errorCode !== 'unknown_operation';
        } catch (AgentException) {
            // reported through $agentError above when the agent is down
        }

        $ns = ($this->nameservers)($domain->name);
        sort($ns);
        $onCloudflare = $ns !== [] && array_filter($ns, fn (string $n): bool => ! str_ends_with($n, '.ns.cloudflare.com')) === [];

        // The certificate: the domain's zone certificate on the server.
        $certificate = null;
        $managed = in_array($domain->name, $tls['zones'] ?? [], true);
        foreach ($tls['certificates'] ?? [] as $c) {
            if ($c['name'] === 'zone-'.$domain->name) {
                $certificate = $c;
            }
        }
        $securing = HostingJob::query()->active()->where('type', 'domain.secure')->where('resource', $domain->name)->exists();
        $ssl = match (true) {
            $securing => 'pending',
            $managed && ($certificate['status'] ?? '') === 'valid' => 'active',
            $managed => 'error',
            default => 'none',
        };

        $https = [];
        foreach ($tls['hostnames'] ?? [] as $h) {
            $https[$h['hostname']] = $h['status'] === 'https';
        }
        $rows = [];
        $user = Auth::user();
        foreach ($domain->hostnames() as $h) {
            // A website of another account (left from before the domain was managed) is not named.
            $mine = $h->application !== null && $user !== null && $user->can('view', $h->application);
            $rows[] = $this->hostnameRow($domain, $h->hostname, $mine ? $h->application->label() : null, $mine ? $h->application->slug : null,
                $publicIp, $records, (bool) ($https[$h->hostname] ?? false));
        }
        $dnsOk = array_filter($rows, fn (array $r): bool => ! in_array($r['status'], ['ok', 'proxied'], true)) === [];

        $connected = ($zone['token'] ?? null) === 'ok';
        $cloudflareStatus = $connected ? ($zone['status'] ?? null) : null;
        [$state, $message] = match (true) {
            $domain->suspended_at !== null => ['suspended', 'Suspended by the administrator: its websites keep their hostnames, but none can be added.'],
            ($zone['token'] ?? null) === 'broad' => ['dns_error', 'The Cloudflare token now reaches more than this domain, so CloudOps stopped using it. Connect a token for this domain only.'],
            ! $domain->isVerified() => ['unverified', 'Not verified yet: connect a Cloudflare token made for this domain only (below) to prove it is yours, or ask the administrator to approve it.'],
            ! $onCloudflare && $cloudflareStatus !== 'active' => ['cloudflare_error', $ns === []
                ? "No nameserver answers for {$domain->name} yet. Add the domain to Cloudflare, then set Cloudflare's two nameservers at the company where you bought it."
                : 'The domain uses other nameservers ('.implode(', ', array_slice($ns, 0, 2)).'). At the company where you bought it, replace them with the two Cloudflare nameservers shown in your Cloudflare dashboard.'],
            $ssl === 'error' => ['ssl_error', 'The certificate is missing or expired: secure the domain again.'],
            ! $dnsOk => ['dns_error', 'Some hostnames do not point at this server yet: see the DNS records below.'],
            $ssl === 'active' => ['active', $rows === [] ? 'Ready. Add a hostname to give a website an address under it.' : 'Ready: every hostname is served over HTTPS.'],
            $ssl === 'pending' => ['verifying', 'The certificate is being issued.'],
            default => ['pending', 'On Cloudflare. Secure it with HTTPS to serve its websites over HTTPS.'],
        };

        $domain->update([
            'status' => $state, 'message' => $message, 'ssl_status' => $ssl,
            'nameserver_status' => $ns === [] ? 'none' : ($onCloudflare ? 'cloudflare' : 'other'),
            'dns_status' => $rows === [] ? 'unknown' : ($dnsOk ? 'ok' : 'issues'),
            'dns_connected' => $connected, 'cloudflare_zone_id' => $connected ? ($zone['zone_id'] ?? null) : null,
            'cloudflare_status' => $cloudflareStatus,
            'nameservers' => $connected && ($zone['name_servers'] ?? []) !== [] ? $zone['name_servers'] : ($ns === [] ? null : $ns),
            'checked_at' => now(),
        ]);

        return ['nameservers' => $ns, 'records' => $records, 'hostnames' => $rows, 'certificate' => $certificate, 'dns_supported' => $dnsSupported, 'agent_error' => $agentError];
    }

    /**
     * One hostname's DNS: the record a proxied website address needs (A to this server) and what
     * is there now, from Cloudflare when connected, otherwise from public DNS.
     *
     * @param  ?list<array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}>  $records
     * @return array{hostname: string, name: string, website: ?string, slug: ?string, expected: string, current: list<string>, status: string, https: bool}
     */
    private function hostnameRow(Domain $domain, string $hostname, ?string $website, ?string $slug, string $publicIp, ?array $records, bool $https): array
    {
        $row = ['hostname' => $hostname, 'name' => $domain->relative($hostname), 'website' => $website, 'slug' => $slug,
            'expected' => $publicIp !== '' ? "A {$publicIp} (proxied)" : 'A this server (proxied)', 'current' => [], 'status' => 'missing', 'https' => $https];
        if ($records !== null) {
            $mine = array_values(array_filter($records, fn (array $r): bool => $r['name'] === $hostname && in_array($r['type'], ['A', 'AAAA', 'CNAME'], true)));
            $row['current'] = array_map(fn (array $r): string => "{$r['type']} {$r['content']}".($r['proxied'] ? ' (proxied)' : ''), $mine);
            $row['status'] = match (true) {
                $mine === [] => 'missing',
                $publicIp !== '' && array_filter($mine, fn (array $r): bool => $r['type'] === 'A' && $r['content'] === $publicIp) !== [] => 'ok',
                default => 'elsewhere',
            };

            return $row;
        }
        $found = $this->dns->check($hostname, $publicIp);
        $row['current'] = array_map(fn (string $ip): string => "A {$ip}", $found['addresses']);
        $row['status'] = match ($found['status']) {
            'ok' => 'ok', 'cloudflare' => 'proxied', 'missing' => 'missing', 'unchecked' => 'unchecked', default => 'elsewhere',
        };

        return $row;
    }
}
