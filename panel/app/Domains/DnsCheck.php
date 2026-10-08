<?php

declare(strict_types=1);

namespace App\Domains;

use Closure;

/**
 * Where a hostname's A records point, compared with this server's public address. A record at
 * Cloudflare's addresses means the hostname is proxied (orange cloud): the origin cannot be seen
 * from DNS, which is expected.
 */
final class DnsCheck
{
    /** Cloudflare's published IPv4 ranges (https://www.cloudflare.com/ips-v4). */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    ];

    private const TWO_LABEL_SUFFIXES = [
        'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'co.jp', 'co.za',
        'com.br', 'com.mx', 'com.tr', 'co.in', 'co.ma', 'net.ma', 'org.ma', 'com.cn', 'com.sg',
    ];

    /** @var Closure(string): list<string> */
    private Closure $resolve;

    /**
     * @param  (Closure(string): list<string>)|null  $resolve  hostname to IPv4 addresses (tests)
     */
    public function __construct(?Closure $resolve = null)
    {
        $this->resolve = $resolve ?? static function (string $hostname): array {
            $records = @dns_get_record($hostname, DNS_A);
            if (! is_array($records)) {
                return [];
            }

            return array_values(array_filter(array_map(static fn (array $r): string => (string) ($r['ip'] ?? ''), $records)));
        };
    }

    /**
     * @return array{status: 'ok'|'cloudflare'|'elsewhere'|'missing'|'unchecked', addresses: list<string>}
     */
    public function check(string $hostname, string $publicIp): array
    {
        $addresses = ($this->resolve)($hostname);
        sort($addresses);
        if ($addresses === []) {
            return ['status' => 'missing', 'addresses' => []];
        }
        if ($publicIp === '') {
            return ['status' => 'unchecked', 'addresses' => $addresses];
        }
        if (in_array($publicIp, $addresses, true)) {
            return ['status' => 'ok', 'addresses' => $addresses];
        }
        $proxied = array_filter($addresses, fn (string $ip): bool => $this->isCloudflare($ip));

        return ['status' => count($proxied) === count($addresses) ? 'cloudflare' : 'elsewhere', 'addresses' => $addresses];
    }

    /**
     * The record to create at the DNS provider: its name relative to the zone ('@' for the zone
     * apex, 'www', 'api'...) and the zone. The zone is taken as the last two labels, or three
     * under a common two-label public suffix (co.uk, com.au...): good enough for instructions.
     *
     * @return array{name: string, zone: string}
     */
    public static function record(string $hostname): array
    {
        $labels = explode('.', $hostname);
        $suffix = implode('.', array_slice($labels, -2));
        $zoneLabels = in_array($suffix, self::TWO_LABEL_SUFFIXES, true) ? 3 : 2;
        if (count($labels) <= $zoneLabels) {
            return ['name' => '@', 'zone' => $hostname];
        }

        return ['name' => implode('.', array_slice($labels, 0, -$zoneLabels)), 'zone' => implode('.', array_slice($labels, -$zoneLabels))];
    }

    private function isCloudflare(string $ip): bool
    {
        $addr = ip2long($ip);
        if ($addr === false) {
            return false;
        }
        foreach (self::CLOUDFLARE as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if (($addr & $mask) === (ip2long($net) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
