<?php

declare(strict_types=1);

namespace App\Domains;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Models\Domain;
use App\Support\Activity;

/**
 * DNS records that follow a website's addresses (M4, §62): when an address under a managed domain
 * with Cloudflare DNS connected is given to a website, its record (A to this server, proxied) is
 * created; when it is taken away, the record is deleted, but only one CloudOps made itself (the
 * agent never changes another), and never the domain's own name or www, which the parked
 * "coming soon" page keeps serving. Each step is best effort: it is reported, never fatal.
 */
final class DnsRecords
{
    public function __construct(private readonly Agent $agent) {}

    /**
     * Point $hostname at this server. A note for the person, or null when DNS is not managed here.
     */
    public function ensure(string $hostname): ?string
    {
        $domain = $this->managed($hostname);
        $ip = (string) config('cloudops.server.public_ip', '');
        if ($domain === null || $ip === '') {
            return null;
        }
        try {
            $done = $this->agent->setDnsRecord($domain->name, $hostname, 'A', $ip, true);
        } catch (AgentException $e) {
            return "Its DNS record was not created: {$e->getMessage()}";
        }
        if ($done['action'] !== 'unchanged') {
            Activity::log('domain.dns', ucfirst($done['action'])." the DNS record of {$hostname} (proxied, to this server)", account: $domain->hosting_account_id);
        }

        return $done['action'] === 'unchanged' ? 'Its DNS record already pointed at this server.' : 'Its DNS record was created (proxied by Cloudflare).';
    }

    /**
     * Delete the record CloudOps made for $hostname. A note, or null when there was nothing to do.
     */
    public function remove(string $hostname): ?string
    {
        $domain = $this->managed($hostname);
        if ($domain === null || $hostname === $domain->name || $hostname === "www.{$domain->name}") {
            return null;
        }
        try {
            foreach ($this->agent->dnsRecords($domain->name) as $record) {
                if ($record['managed'] && $record['name'] === $hostname) {
                    $this->agent->deleteDnsRecord($domain->name, $record['id']);
                    Activity::log('domain.dns', "Deleted the DNS record of {$hostname}, which CloudOps made", account: $domain->hosting_account_id);

                    return 'Its DNS record, made by CloudOps, was deleted.';
                }
            }
        } catch (AgentException $e) {
            return "Its DNS record was not deleted: {$e->getMessage()}";
        }

        return null;
    }

    private function managed(string $hostname): ?Domain
    {
        $domain = Domain::covering($hostname);

        return $domain !== null && $domain->dns_connected && $domain->suspended_at === null ? $domain : null;
    }
}
