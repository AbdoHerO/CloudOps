<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use RuntimeException;
use ZipArchive;

/**
 * A whole CloudOps server in memory, for the hosting acceptance test (M12): websites, their
 * files, releases, deployments, databases, settings, backups, managed domains, certificates and
 * Cloudflare DNS records. Every request the panel sends must match its contract (params) and every
 * answer given back matches the agent's result contract, so the panel is exercised against the
 * agent's real interface, end to end, without a server.
 */
final class SimulatedServer extends Agent
{
    /** @var list<array{op: string, params: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> slug => application record */
    public array $apps = [];

    /** @var array<string, array<string, array<string, string>>> slug => area => path => content ("/" suffix: folder) */
    public array $files = [];

    /** @var array<string, string> slug => .env */
    public array $env = [];

    /** @var array<string, list<array<string, mixed>>> slug => deployments, oldest first */
    public array $deployments = [];

    /** @var array<string, list<array<string, mixed>>> slug => backups, oldest first */
    public array $backups = [];

    /** @var list<string> managed domains with a certificate */
    public array $zones = [];

    /** @var array<string, bool> zone => DNS token connected */
    public array $dnsTokens = [];

    /** @var array<string, list<array<string, mixed>>> zone => records */
    public array $records = [];

    /** @var array<string, array<string, array<string, mixed>>> slug => id => off-server copy (R2), with the key it is encrypted to */
    public array $remote = [];

    /** The storage cannot be reached (every R2 operation fails). */
    public bool $remoteDown = false;

    /** When set, R2 refuses any other secret, as Cloudflare does. */
    public ?string $r2Secret = null;

    private int $seq = 0;

    public function __construct(private readonly string $transferDir) {}

    protected function run(string $operation, array $params = []): array
    {
        if (! Contracts::params($operation, $params === [] ? new \stdClass : $params)) {
            throw new RuntimeException("the panel sent {$operation} parameters that break its contract: ".json_encode($params));
        }
        $this->calls[] = ['op' => $operation, 'params' => $params];
        $method = 'op'.str_replace(' ', '', ucwords(str_replace(['.', '_'], ' ', $operation)));
        if (! method_exists($this, $method)) {
            throw new RuntimeException("the simulated server does not serve {$operation}");
        }
        /** @var array<string, mixed> $result */
        $result = $this->{$method}($params);
        if (! Contracts::valid($result, Contracts::BASE.'operations.schema.json#/$defs/'.$operation.'.result')) {
            throw new RuntimeException("the simulated answer of {$operation} breaks its contract: ".json_encode($result));
        }

        return $result;
    }

    /** @return list<string> */
    public function ops(): array
    {
        return array_column($this->calls, 'op');
    }

    private function simNow(): string
    {
        return '2026-10-09T10:'.sprintf('%02d:%02d', intdiv($this->seq, 60) % 60, $this->seq % 60).'Z';
    }

    private function simId(): string
    {
        $this->seq++;

        return sprintf('20261009T10%04dZ', $this->seq);
    }

    private function simApp(string $slug): array
    {
        return $this->apps[$slug] ?? throw new AgentError('not_found', "no application {$slug}");
    }

    // --- server ------------------------------------------------------------------------------

    private function opSystemCapacityRead(array $p): array
    {
        return RecordingAgent::capacitySample(count($this->apps));
    }

    private function opTlsStatus(array $p): array
    {
        $hostnames = [];
        foreach ($this->apps as $slug => $a) {
            foreach ($a['hostnames'] as $h) {
                $zone = null;
                foreach ($this->zones as $z) {
                    if (($h === $z || str_ends_with($h, ".{$z}")) && strlen($z) > strlen((string) $zone)) {
                        $zone = $z;
                    }
                }
                $covered = $zone !== null && ($h === $zone || substr_count(substr($h, 0, -strlen($zone) - 1), '.') === 0);
                $hostnames[] = ['hostname' => $h, 'slug' => $slug, 'zone' => $zone, 'certificate' => $covered ? "zone-{$zone}" : null, 'status' => $covered ? 'https' : 'http'];
            }
        }

        return ['zones' => $this->zones, 'token' => 'ok', 'validity_days' => 365, 'renew_before_days' => 30,
            'certificates' => array_map(fn (string $z): array => ['name' => "zone-{$z}", 'names' => [$z, "*.{$z}"], 'not_before' => '2026-10-09T00:00:00Z',
                'not_after' => '2027-10-09T00:00:00Z', 'days_left' => 365, 'status' => 'valid', 'in_use' => true], $this->zones),
            'hostnames' => $hostnames, 'last_run' => null];
    }

    private function opTlsZoneAdd(array $p): array
    {
        if (! in_array($p['zone'], $this->zones, true)) {
            $this->zones[] = $p['zone'];
        }

        return ['zone' => $p['zone'], 'run' => ['at' => $this->simNow(), 'trigger' => 'panel', 'failed' => 0,
            'results' => [['certificate' => "zone-{$p['zone']}", 'action' => 'issued', 'detail' => 'valid until 2027-10-09']]]];
    }

    // --- Cloudflare DNS ------------------------------------------------------------------------

    private function simZoneEntry(string $zone): array
    {
        $on = $this->dnsTokens[$zone] ?? false;

        return ['zone' => $zone, 'connected' => $on, 'token' => $on ? 'ok' : 'missing', 'zone_id' => $on ? md5($zone) : null,
            'status' => $on ? 'active' : null, 'name_servers' => $on ? ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'] : []];
    }

    private function opDnsZoneConnect(array $p): array
    {
        $this->dnsTokens[$p['zone']] = true; // the token itself is not kept here either

        return ['zone' => $p['zone'], 'zone_id' => md5($p['zone']), 'status' => 'active', 'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']];
    }

    private function opDnsZoneStatus(array $p): array
    {
        return ['zones' => array_map(fn (string $z): array => $this->simZoneEntry($z), $p['zones'] ?? array_keys(array_filter($this->dnsTokens)))];
    }

    private function opDnsRecordsList(array $p): array
    {
        if (! ($this->dnsTokens[$p['zone']] ?? false)) {
            throw new AgentError('precondition_failed', 'Cloudflare DNS is not connected for this domain');
        }

        return ['zone' => $p['zone'], 'records' => $this->records[$p['zone']] ?? []];
    }

    private function opDnsRecordSet(array $p): array
    {
        foreach ($this->records[$p['zone']] ?? [] as $i => $r) {
            if ($r['name'] === $p['name'] && $r['type'] === $p['type']) {
                $this->records[$p['zone']][$i]['content'] = $p['content'];

                return ['action' => 'updated', 'record' => $this->records[$p['zone']][$i]];
            }
        }
        $record = ['id' => md5($p['name'].$p['type']), 'type' => $p['type'], 'name' => $p['name'], 'content' => $p['content'], 'proxied' => $p['proxied'], 'ttl' => 1, 'managed' => true];
        $this->records[$p['zone']][] = $record;

        return ['action' => 'created', 'record' => $record];
    }

    // --- websites ------------------------------------------------------------------------------

    private function opAppCreate(array $p): array
    {
        $slug = $p['slug'];
        if (isset($this->apps[$slug])) {
            throw new AgentError('conflict', 'an application with this slug already exists');
        }
        if (($this->backups[$slug] ?? []) !== [] && ! ($p['adopt_backups'] ?? false)) {
            throw new AgentError('conflict', "backups of an earlier website named {$slug} are kept on this server: delete them first, or reuse them explicitly (adopt_backups)");
        }
        // The agent's own checks of the type options (checkTypeOptions).
        if (($p['spa_fallback'] ?? false) && $p['type'] !== 'static') {
            throw new AgentError('invalid_params', 'spa_fallback is for static websites');
        }
        if (isset($p['memory_mb']) && ! in_array($p['type'], ['nextjs', 'node'], true)) {
            throw new AgentError('invalid_params', 'memory_mb is for Next.js websites and Node.js apps');
        }
        $this->apps[$slug] = [
            'slug' => $slug, 'type' => $p['type'], 'php_version' => $p['php_version'], 'node_version' => null, 'hostnames' => $p['hostnames'],
            'document_root' => $p['document_root'] ?? ($p['type'] === 'laravel' ? 'public' : '.'), 'health_path' => $p['health_path'] ?? ($p['type'] === 'laravel' ? '/up' : '/'),
            'source' => $p['source'] ?? 'git',
            'repository' => $p['repository'] ?? null, 'linux_user' => "co-{$slug}", 'created_at' => $this->simNow(), 'current_release' => null,
            'database' => null, 'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false,
        ];
        if ($p['type'] === 'static') {
            $this->apps[$slug]['spa_fallback'] = (bool) ($p['spa_fallback'] ?? false);
        }
        if (in_array($p['type'], ['nextjs', 'node'], true)) {
            $this->apps[$slug]['runtime'] = ['port' => 42000 + 2 * (count(array_filter($this->apps, fn (array $a): bool => isset($a['runtime']) || in_array($a['type'], ['nextjs', 'node'], true))) - 1),
                'memory_mb' => $p['memory_mb'] ?? 512, 'active_slot' => ''];
        }
        $this->files[$slug] = ['source' => [], 'live' => [], 'storage' => [], 'logs' => []];
        // Only a Laravel website starts with a .env (and its APP_KEY).
        $this->env[$slug] = $p['type'] === 'laravel' ? "APP_NAME=Laravel\nAPP_ENV=production\nAPP_KEY=base64:c2VjcmV0LWFwcC1rZXktdmFsdWUtMTIzNDU2Nzg5MDEy\nAPP_URL=https://{$p['hostnames'][0]}\n" : '';
        $this->deployments[$slug] = [];
        $this->backups[$slug] ??= [];

        return ['application' => $this->apps[$slug], 'deploy_key' => ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl co-'.$slug,
            'fingerprint' => 'SHA256:Hq3x9m0sQe2b4Jt7Yw1uP6vR8kLzN5cD0aF3gH7jK2a']];
    }

    private function opAppRead(array $p): array
    {
        $record = $this->simApp($p['slug']);
        // Hostnames served over HTTPS, as the agent records them once a certificate serves them.
        foreach ($this->opTlsStatus([])['hostnames'] as $h) {
            if ($h['slug'] === $p['slug'] && $h['status'] === 'https') {
                $record['tls'][$h['hostname']] = ['method' => 'origin_ca', 'not_after' => '2027-10-09T00:00:00Z', 'certificate' => $h['certificate']];
            }
        }

        return ['application' => $record];
    }

    private function opAppUpdate(array $p): array
    {
        $app = $this->simApp($p['slug']);
        if ((isset($p['document_root']) || isset($p['spa_fallback'])) && $app['type'] !== 'static') {
            throw new AgentError('invalid_params', 'the public folder and the single-page fallback can be changed for static websites');
        }
        if (isset($p['memory_mb']) && ! in_array($app['type'], ['nextjs', 'node'], true)) {
            throw new AgentError('invalid_params', 'the memory limit (256, 512, 1024 or 2048 MB) is for Next.js websites and Node.js apps');
        }
        foreach (['health_path', 'document_root', 'spa_fallback', 'repository'] as $key) {
            if (array_key_exists($key, $p)) {
                $app[$key] = $p[$key];
            }
        }
        if (isset($p['memory_mb'])) {
            $app['runtime']['memory_mb'] = $p['memory_mb'];
            if ($app['runtime']['active_slot'] !== '' && ! ($app['suspended'] ?? false)) {
                $app['runtime']['active_slot'] = $app['runtime']['active_slot'] === 'a' ? 'b' : 'a'; // restarted on the other slot
            }
        }
        $this->apps[$p['slug']] = $app;

        return ['application' => $app];
    }

    private function opAppRuntimeStatus(array $p): array
    {
        $app = $this->simApp($p['slug']);
        $rt = $app['runtime'] ?? throw new AgentError('precondition_failed', 'this website has no Node.js runtime (it is not a Next.js website)');
        $state = match (true) {
            $app['suspended'] ?? false => 'suspended',
            $rt['active_slot'] === '' => 'not_deployed',
            default => 'running',
        };
        $slots = array_map(fn (string $s): array => ['slot' => $s, 'state' => $state === 'running' && $s === $rt['active_slot'] ? 'active' : 'inactive',
            'pid' => $state === 'running' && $s === $rt['active_slot'] ? 4242 : 0, 'memory_bytes' => $state === 'running' && $s === $rt['active_slot'] ? 83886080 : 0,
            'restarts' => 0, 'since' => '', 'port' => $rt['port'] + ($s === 'b' ? 1 : 0), 'enabled' => $state === 'running' && $s === $rt['active_slot']], ['a', 'b']);

        return ['state' => $state, 'active_slot' => $rt['active_slot'], 'port' => $rt['port'], 'memory_mb' => $rt['memory_mb'], 'slots' => $slots];
    }

    private function opAppRuntimeRestart(array $p): array
    {
        if ($this->opAppRuntimeStatus($p)['state'] !== 'running') {
            throw new AgentError('precondition_failed', 'the website has no running process to restart (deploy it first, or resume it)');
        }
        $slot = $this->apps[$p['slug']]['runtime']['active_slot'] === 'a' ? 'b' : 'a';
        $this->apps[$p['slug']]['runtime']['active_slot'] = $slot;

        return ['restarted' => true, 'active_slot' => $slot, 'detail' => "slot {$slot} healthy; traffic moved to slot {$slot}"];
    }

    private function opAppHostnamesSet(array $p): array
    {
        $this->simApp($p['slug']);
        $this->apps[$p['slug']]['hostnames'] = $p['hostnames'];

        return ['application' => $this->apps[$p['slug']]];
    }

    private function opAppDelete(array $p): array
    {
        if ($p['confirm'] !== $p['slug']) {
            throw new AgentError('invalid_params', 'confirm must repeat the exact slug');
        }
        $app = $this->simApp($p['slug']);
        if ($app['database'] !== null) {
            throw new AgentError('precondition_failed', 'the application has a database: delete it first (db.delete)');
        }
        unset($this->apps[$p['slug']], $this->files[$p['slug']], $this->env[$p['slug']], $this->deployments[$p['slug']]);
        if ($p['delete_backups'] ?? false) {
            unset($this->backups[$p['slug']]);
        }

        return ['deleted' => true, 'removed' => ["/srv/cloudops/apps/{$p['slug']}"]];
    }

    private function opDbDelete(array $p): array
    {
        $this->simApp($p['slug']);
        $this->apps[$p['slug']]['database'] = null;

        return ['deleted' => true];
    }

    private function opAppSuspend(array $p): array
    {
        $app = $this->simApp($p['slug']);
        $changed = ! ($app['suspended'] ?? false);
        $this->apps[$p['slug']]['suspended'] = true;

        return ['suspended' => true, 'changed' => $changed, 'workers_stopped' => true, 'scheduler_stopped' => true];
    }

    private function opAppResume(array $p): array
    {
        $app = $this->simApp($p['slug']);
        $changed = (bool) ($app['suspended'] ?? false);
        unset($this->apps[$p['slug']]['suspended']);

        return ['suspended' => false, 'changed' => $changed, 'workers' => $app['workers']['count'], 'scheduler' => $app['scheduler']];
    }

    private function opBackupKeptList(array $p): array
    {
        $out = [];
        foreach ($this->backups as $slug => $list) {
            if (! isset($this->apps[$slug]) && $list !== []) {
                $out[] = ['slug' => $slug, 'backups' => array_reverse($list), 'size_bytes' => array_sum(array_column($list, 'size_bytes'))];
            }
        }

        return ['websites' => $out];
    }

    private function opBackupKeptDelete(array $p): array
    {
        if ($p['confirm'] !== $p['slug']) {
            throw new AgentError('invalid_params', 'confirm must repeat the exact slug');
        }
        if (isset($this->apps[$p['slug']])) {
            throw new AgentError('precondition_failed', 'this website exists: manage its backups on its own page');
        }
        $deleted = [];
        foreach ($this->backups[$p['slug']] ?? [] as $b) {
            if (! isset($p['backup_id']) || $b['id'] === $p['backup_id']) {
                $deleted[] = $b['id'];
            }
        }
        $this->backups[$p['slug']] = array_values(array_filter($this->backups[$p['slug']] ?? [], fn (array $b): bool => ! in_array($b['id'], $deleted, true)));
        if ($this->backups[$p['slug']] === []) {
            unset($this->backups[$p['slug']]);
        }

        return ['deleted' => $deleted];
    }

    private function opDnsRecordDelete(array $p): array
    {
        $found = array_values(array_filter($this->records[$p['zone']] ?? [], fn (array $r): bool => $r['id'] === $p['id']));
        if ($found === [] || ! $found[0]['managed']) {
            throw new AgentError('precondition_failed', 'only a record CloudOps made can be deleted');
        }
        $this->records[$p['zone']] = array_values(array_filter($this->records[$p['zone']], fn (array $r): bool => $r['id'] !== $p['id']));

        return ['deleted' => true, 'record' => $found[0]];
    }

    private function opAppDeploykeyRead(array $p): array
    {
        return ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl co-'.$p['slug'], 'fingerprint' => 'SHA256:Hq3x9m0sQe2b4Jt7Yw1uP6vR8kLzN5cD0aF3gH7jK2a'];
    }

    private function opDbCreate(array $p): array
    {
        $name = 'co_'.str_replace('-', '_', $p['slug']);
        $this->apps[$p['slug']]['database'] = ['name' => $name, 'user' => $name];
        $this->env[$p['slug']] .= "DB_CONNECTION=mysql\nDB_DATABASE={$name}\nDB_USERNAME={$name}\nDB_PASSWORD=Gen3rated-Db-Passw0rd\n";

        return ['database' => $name, 'user' => $name, 'env_updated' => true];
    }

    private function opDbStatus(array $p): array
    {
        $db = $this->simApp($p['slug'])['database'];

        $name = 'co_'.str_replace('-', '_', $p['slug']); // the agent names the database before it exists

        return ['exists' => $db !== null, 'database' => $db['name'] ?? $name, 'user' => $db['user'] ?? $name, 'tables' => $db !== null ? 12 : 0, 'size_bytes' => $db !== null ? 196608 : 0];
    }

    private function opAppEnvRead(array $p): array
    {
        $masked = [];
        $content = (string) preg_replace_callback('/^(APP_KEY|DB_PASSWORD)=.*$/m', function (array $m) use (&$masked): string {
            $masked[] = $m[1];

            return "{$m[1]}=***";
        }, $this->env[$p['slug']] ?? '');

        return ['exists' => true, 'content' => $content, 'masked_keys' => $masked];
    }

    private function opAppEnvWrite(array $p): array
    {
        $old = $this->env[$p['slug']];
        $content = (string) preg_replace_callback('/^(APP_KEY|DB_PASSWORD)=\*\*\*$/m', function (array $m) use ($old): string {
            preg_match('/^'.$m[1].'=.*$/m', $old, $kept);

            return $kept[0] ?? $m[0];
        }, $p['content']);
        $this->env[$p['slug']] = $content;

        return ['bytes' => strlen($content), 'refreshed' => (bool) ($p['refresh'] ?? false)];
    }

    // --- files --------------------------------------------------------------------------------

    private function &simArea(array $p): array
    {
        $this->simApp($p['slug']);

        return $this->files[$p['slug']][$p['area']];
    }

    private function opFilesystemUpload(array $p): array
    {
        $content = (string) file_get_contents($this->transferDir.'/'.$p['transfer']);
        $files = &$this->simArea($p);
        $replaced = isset($files[$p['path']]);
        $files[$p['path']] = $content;

        return ['path' => $p['path'], 'size' => strlen($content), 'sha256' => hash('sha256', $content), 'replaced' => $replaced];
    }

    private function opFilesystemWrite(array $p): array
    {
        return $this->opFilesystemUpload($p);
    }

    private function opFilesystemExtract(array $p): array
    {
        $files = &$this->simArea($p);
        $tmp = tempnam(sys_get_temp_dir(), 'sim');
        file_put_contents($tmp, $files[$p['path']]);
        $zip = new ZipArchive;
        $zip->open($tmp);
        $count = 0;
        $bytes = 0;
        $skipped = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $relative = ($p['strip_root'] ?? false) ? (string) preg_replace('#^[^/]+/#', '', $name) : $name;
            if ($relative === '' || str_ends_with($relative, '/')) {
                continue;
            }
            if (preg_match('#(^|/)\.env$#', $relative) === 1) {
                $skipped[] = "{$relative} (protected: .env)";

                continue;
            }
            $content = (string) $zip->getFromIndex($i);
            $files[ltrim(($p['to'] ?? '').'/'.$relative, '/')] = $content;
            $count++;
            $bytes += strlen($content);
        }
        $zip->close();
        @unlink($tmp);

        return ['to' => (string) ($p['to'] ?? ''), 'files' => $count, 'folders' => 0, 'bytes' => $bytes, 'skipped' => $skipped];
    }

    private function opFilesystemDelete(array $p): array
    {
        $files = &$this->simArea($p);
        foreach ($p['paths'] as $path) {
            foreach (array_keys($files) as $f) {
                if ($f === $path || $f === $path.'/' || str_starts_with($f, $path.'/')) {
                    unset($files[$f]);
                }
            }
        }

        return ['deleted' => $p['paths']];
    }

    private function opFilesystemMkdir(array $p): array
    {
        $files = &$this->simArea($p);
        $files[$p['path'].'/'] = '';

        return ['path' => $p['path']];
    }

    private function opFilesystemDetect(array $p): array
    {
        $files = $this->simArea($p);
        $laravel = isset($files['artisan'], $files['public/index.php']) && str_contains($files['composer.json'] ?? '', 'laravel/framework');

        $type = match (true) {
            $laravel => 'laravel',
            isset($files['index.php']) => 'php',
            isset($files['index.html']) => 'static',
            default => 'unknown',
        };

        return ['type' => $type, 'document_root' => $laravel ? 'public' : '.', 'root' => '',
            'php' => '^8.2', 'framework' => $laravel ? '^12.0' : '', 'composer' => isset($files['composer.json']), 'package_json' => isset($files['package.json']),
            'env_example' => isset($files['.env.example']), 'database' => $laravel, 'exposed_secrets' => [], 'notes' => []];
    }

    private function opFilesystemList(array $p): array
    {
        $files = $this->simArea($p);
        $dir = trim((string) ($p['path'] ?? ''), '/');
        $entries = [];
        foreach ($files as $path => $content) {
            $isDir = str_ends_with($path, '/');
            $path = rtrim($path, '/');
            $parent = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
            // every folder on the way is listed too
            $rest = $dir === '' ? $path : (str_starts_with($path, $dir.'/') ? substr($path, strlen($dir) + 1) : null);
            if ($rest === null || $rest === '') {
                continue;
            }
            $name = explode('/', $rest)[0];
            $folder = $isDir || str_contains($rest, '/');
            $entries[$name] ??= ['name' => $name, 'path' => ltrim("{$dir}/{$name}", '/'), 'type' => $folder ? 'dir' : 'file',
                'size' => $folder ? 0 : strlen($content), 'modified' => '2026-10-09T10:00:00Z', 'mode' => $folder ? '0755' : '0644'];
            unset($parent);
        }
        ksort($entries);

        return ['area' => $p['area'], 'path' => $dir, 'exists' => true, 'entries' => array_values($entries), 'total' => count($entries), 'truncated' => false];
    }

    private function opFilesystemRead(array $p): array
    {
        $files = $this->simArea($p);
        $content = $files[$p['path']] ?? throw new AgentError('not_found', 'no such file');

        return ['path' => $p['path'], 'size' => strlen($content), 'modified' => '2026-10-09T10:00:00Z', 'sha256' => hash('sha256', $content), 'content' => $content];
    }

    // --- deployments ----------------------------------------------------------------------------

    private function simDeployment(string $slug, string $trigger, ?string $release, ?string $previous): array
    {
        return ['id' => $this->simId(), 'slug' => $slug, 'status' => 'successful', 'trigger' => $trigger, 'ref' => $this->apps[$slug]['source'] === 'upload' ? 'upload' : 'main',
            'commit' => null, 'release' => $release, 'previous_release' => $previous, 'started_at' => $this->simNow(), 'finished_at' => $this->simNow(),
            'steps' => array_map(fn (string $s): array => ['name' => $s, 'status' => 'ok', 'duration_ms' => 1200], ['publish', 'composer', 'migrate', 'switch', 'health']), 'error' => null];
    }

    private function opDeployRun(array $p): array
    {
        $slug = $p['slug'];
        $previous = $this->simApp($slug)['current_release'];
        $d = $this->simDeployment($slug, $p['trigger'], null, $previous);
        $d['release'] = $d['id'];
        $this->deployments[$slug][] = $d;
        $this->apps[$slug]['current_release'] = $d['id'];
        $this->files[$slug]['live'] = $this->files[$slug]['source']; // the published release
        if (isset($this->apps[$slug]['runtime'])) {
            // A Next.js release starts on the slot that was not live, then takes the traffic.
            $this->apps[$slug]['runtime']['active_slot'] = $this->apps[$slug]['runtime']['active_slot'] === 'a' ? 'b' : 'a';
        }

        return ['deployment' => $d];
    }

    private function opDeployList(array $p): array
    {
        $slug = $p['slug'];

        return ['current_release' => $this->simApp($slug)['current_release'], 'releases' => array_values(array_filter(array_column($this->deployments[$slug], 'release'))),
            'deployments' => array_reverse($this->deployments[$slug])];
    }

    private function opDeployRead(array $p): array
    {
        foreach ($this->deployments[$p['slug']] ?? [] as $d) {
            if ($d['id'] === $p['id']) {
                return ['deployment' => $d, 'log' => ['10:00:00 == publish', '10:00:02 == composer', '10:00:20 == switch', "10:00:21 live: {$d['id']}"]];
            }
        }
        throw new AgentError('not_found', 'no such deployment');
    }

    private function opDeployRevert(array $p): array
    {
        $slug = $p['slug'];
        $current = $this->simApp($slug)['current_release'];
        $releases = array_values(array_filter(array_column($this->deployments[$slug], 'release')));
        $target = $p['release'] ?? null;
        if ($target === null) {
            $before = array_values(array_filter($releases, fn (string $r): bool => $r < (string) $current));
            $target = end($before) ?: throw new AgentError('precondition_failed', 'no previous release');
        }
        $d = $this->simDeployment($slug, 'revert', $target, $current);
        $this->deployments[$slug][] = $d;
        $this->apps[$slug]['current_release'] = $target;

        return ['deployment' => $d];
    }

    private function opLogsRead(array $p): array
    {
        if ($p['source'] === 'runtime') {
            return ['lines' => ['Oct 09 10:00:21 cloudops-shop-web-a[4242]:  ✓ Ready in 412ms', 'Oct 09 10:05:02 cloudops-shop-web-a[4242]: GET /api/health 200'], 'truncated' => false];
        }

        return ['lines' => ['[2026-10-09 10:00:21] production.INFO: Shop started', '[2026-10-09 10:05:02] production.INFO: Order 1001 paid'], 'truncated' => false];
    }

    private function opWorkerStatus(array $p): array
    {
        return ['workers' => [], 'scheduler' => false];
    }

    // --- backups ---------------------------------------------------------------------------------

    private function opBackupRun(array $p): array
    {
        $app = $this->simApp($p['slug']);
        $b = ['id' => $this->simId(), 'slug' => $p['slug'], 'created_at' => $this->simNow(), 'database' => $app['database'] !== null, 'files' => true,
            'source' => ($app['source'] ?? 'git') === 'upload', 'size_bytes' => 482133, 'sha256' => hash('sha256', 'backup'.$this->seq), 'location' => 'local'];
        $this->backups[$p['slug']][] = $b;

        return ['backup' => $b];
    }

    private function opBackupList(array $p): array
    {
        return ['backups' => array_reverse($this->backups[$p['slug']] ?? []), 'destination' => ['kind' => 'local', 'off_server' => false]];
    }

    private function opBackupRestore(array $p): array
    {
        $found = array_filter($this->backups[$p['slug']] ?? [], fn (array $b): bool => $b['id'] === $p['backup_id']);
        if ($found === []) {
            throw new AgentError('not_found', 'no such backup');
        }
        $safety = $this->opBackupRun(['slug' => $p['slug']])['backup'];
        $this->backups[$p['slug']][count($this->backups[$p['slug']]) - 1]['label'] = 'safety';

        $b = array_values($found)[0];

        return ['restored' => true, 'database' => $b['database'], 'files' => true, 'source' => $b['source'] ?? false, 'safety_backup' => $safety['id'],
            'health' => ($this->apps[$p['slug']]['health_path'] ?? '/').' -> 200 through Nginx (attempt 1)'];
    }

    private function opBackupDelete(array $p): array
    {
        $before = count($this->backups[$p['slug']] ?? []);
        $this->backups[$p['slug']] = array_values(array_filter($this->backups[$p['slug']] ?? [], fn (array $b): bool => $b['id'] !== $p['backup_id']));

        return ['deleted' => count($this->backups[$p['slug']]) < $before, 'backup_id' => $p['backup_id']];
    }

    // --- off-server copies (R2): each copy remembers the public key it was encrypted to, and opens
    // only with the matching private key, as age does on the real server ------------------------

    /** The public half of a simulated key: derived from the private half, like age's. */
    public static function recipientOf(string $identity): string
    {
        return 'age1'.strtolower(substr($identity, 16));
    }

    private function simRemoteUp(array $p): void
    {
        if ($this->remoteDown) {
            throw new AgentError('operation_failed', 'the storage could not be reached');
        }
        if ($this->r2Secret !== null && ($p['secret_access_key'] ?? null) !== $this->r2Secret) {
            throw new AgentError('precondition_failed', "the storage refused the credentials (check the Access Key ID, the secret and the token's bucket permission)");
        }
    }

    private function simOpens(string $identity, array $copy): void
    {
        if (self::recipientOf($identity) !== $copy['recipient']) {
            throw new AgentError('precondition_failed', 'the backup encryption key does not open this backup');
        }
    }

    private function &simCopy(array $p): array
    {
        if (! isset($this->remote[$p['slug']][$p['backup_id']])) {
            throw new AgentError('not_found', 'no such remote backup');
        }

        return $this->remote[$p['slug']][$p['backup_id']];
    }

    private function opBackupRemoteKey(array $p): array
    {
        if (isset($p['identity'])) {
            return ['recipient' => self::recipientOf($p['identity'])];
        }
        $this->seq++;
        $identity = 'AGE-SECRET-KEY-1'.strtoupper(substr(hash('sha256', 'key'.$this->seq), 0, 58));

        return ['recipient' => self::recipientOf($identity), 'identity' => $identity];
    }

    private function opBackupRemoteTest(array $p): array
    {
        $this->simRemoteUp($p);
        $steps = ['upload', 'download_and_verify', 'list', 'delete'];
        if (isset($p['recipient'], $p['identity'])) {
            $this->simOpens($p['identity'], ['recipient' => $p['recipient']]);
            $steps = ['upload', 'download_and_verify', 'decrypt', 'list', 'delete'];
        }

        return ['steps' => array_map(fn (string $s): array => ['name' => $s, 'ok' => true, 'duration_ms' => 120], $steps), 'bytes' => 65536, 'duration_ms' => 640];
    }

    private function opBackupRemoteUpload(array $p): array
    {
        $this->simRemoteUp($p);
        $found = array_values(array_filter($this->backups[$p['slug']] ?? [], fn (array $b): bool => $b['id'] === $p['backup_id']));
        if ($found === []) {
            throw new AgentError('not_found', 'no such backup');
        }
        $b = $found[0];
        $copy = ['slug' => $p['slug'], 'id' => $b['id'], 'created_at' => $b['created_at'], 'uploaded_at' => $this->simNow(), 'size_bytes' => $b['size_bytes'] + 312,
            'sha256' => hash('sha256', 'copy'.$b['id'].$p['recipient']), 'database' => $b['database'], 'files' => $b['files'], 'complete' => true,
            'key' => "cloudops/always-free-arm/backups/{$p['slug']}/{$b['id']}.tar.age", 'recipient' => $p['recipient']] + (isset($b['label']) ? ['label' => $b['label']] : []);
        $this->remote[$p['slug']][$b['id']] = $copy;

        return ['object' => $copy];
    }

    private function opBackupRemoteList(array $p): array
    {
        $this->simRemoteUp($p);
        $objects = [];
        foreach ($this->remote as $slug => $copies) {
            if (! isset($p['slug']) || $p['slug'] === $slug) {
                array_push($objects, ...array_values($copies));
            }
        }
        $all = array_merge([], ...array_values(array_map('array_values', $this->remote)));

        return ['objects' => $objects, 'usage' => ['objects' => 2 * count($all), 'bytes' => array_sum(array_column($all, 'size_bytes'))]];
    }

    private function opBackupRemoteVerify(array $p): array
    {
        $this->simRemoteUp($p);
        $copy = $this->simCopy($p);
        $this->simOpens($p['identity'], $copy);

        return ['verified' => true, 'object' => $copy];
    }

    private function opBackupRemoteFetch(array $p): array
    {
        $this->simRemoteUp($p);
        $copy = $this->simCopy($p);
        $this->simOpens($p['identity'], $copy);
        foreach ($this->backups[$p['slug']] ?? [] as $b) {
            if ($b['id'] === $p['backup_id']) {
                throw new AgentError('conflict', 'the backup is already on this server');
            }
        }
        $local = ['id' => $copy['id'], 'slug' => $copy['slug'], 'created_at' => $copy['created_at'], 'database' => $copy['database'], 'files' => $copy['files'],
            'size_bytes' => $copy['size_bytes'] - 312, 'sha256' => hash('sha256', 'backup'.$copy['id']), 'location' => 'local'] + (isset($copy['label']) ? ['label' => $copy['label']] : []);
        $this->backups[$p['slug']][] = $local;

        return ['backup' => $local];
    }

    private function opBackupRemoteDelete(array $p): array
    {
        if ($p['confirm'] !== $p['slug']) {
            throw new AgentError('invalid_params', 'the confirmation does not match');
        }
        $this->simCopy($p);
        unset($this->remote[$p['slug']][$p['backup_id']]);

        return ['deleted' => true, 'backup_id' => $p['backup_id']];
    }
}
