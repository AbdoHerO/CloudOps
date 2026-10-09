<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\AuditEvent;
use App\Support\Actor;

/**
 * Typed agent operations. Every call is recorded in the panel's audit_events, in addition to the
 * agent's own audit log.
 */
class Agent
{
    public function __construct(private readonly AgentClient $client) {}

    /**
     * system.prerequisites.read: read-only check of the host prerequisites contract.
     *
     * @return array<string, mixed>
     */
    public function prerequisites(): array
    {
        return $this->run('system.prerequisites.read');
    }

    /**
     * nginx.hostnames.read: every server_name on the host and its owner.
     *
     * @return list<array{hostname: string, owner: string, file: string, slug?: string}>
     */
    public function hostnames(): array
    {
        /** @var list<array{hostname: string, owner: string, file: string, slug?: string}> */
        return $this->run('nginx.hostnames.read')['hostnames'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function applications(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run('app.list')['applications'];
    }

    /**
     * @return array<string, mixed>
     */
    public function application(string $slug): array
    {
        /** @var array<string, mixed> */
        return $this->run('app.read', ['slug' => $slug])['application'];
    }

    /**
     * app.create: Linux user, directories, deploy key, PHP-FPM pool and HTTP site.
     *
     * @param  array{slug: string, type: string, php_version: string, hostnames: list<string>, repository: array{url: string, branch: string}, node_version?: ?string, document_root?: string, health_path?: string}  $params
     * @return array{application: array<string, mixed>, deploy_key: array{public_key: string, fingerprint: string}}
     */
    public function createApplication(array $params): array
    {
        /** @var array{application: array<string, mixed>, deploy_key: array{public_key: string, fingerprint: string}} */
        return $this->run('app.create', $params);
    }

    /**
     * app.delete: removes everything CloudOps created for the application (its database, workers
     * and scheduler must be removed first), and its local backups when $deleteBackups.
     *
     * @return list<string>
     */
    public function deleteApplication(string $slug, string $confirm, bool $deleteBackups = false): array
    {
        $params = ['slug' => $slug, 'confirm' => $confirm];
        if ($deleteBackups) {
            $params['delete_backups'] = true;
        }

        /** @var list<string> */
        return $this->run('app.delete', $params)['removed'];
    }

    /**
     * app.hostnames.set: the application's hostnames, the first being the primary. New ones are
     * refused when anything else on the server serves them.
     *
     * @param  list<string>  $hostnames
     * @return array<string, mixed> the agent's application record
     */
    public function setHostnames(string $slug, array $hostnames): array
    {
        /** @var array<string, mixed> */
        return $this->run('app.hostnames.set', ['slug' => $slug, 'hostnames' => $hostnames])['application'];
    }

    /**
     * app.update: repository, branch and health path (the next deployment uses them); for a static
     * website its public folder and single-page fallback (at once), for a Next.js website its
     * memory limit (the process restarts without downtime).
     *
     * @param  array{url: string, branch: string}|null  $repository
     * @param  array{document_root?: string, spa_fallback?: bool, memory_mb?: int}  $options
     * @return array<string, mixed> the agent's application record
     */
    public function updateApplication(string $slug, ?array $repository, ?string $healthPath, array $options = []): array
    {
        $params = ['slug' => $slug];
        if ($repository !== null) {
            $params['repository'] = $repository;
        }
        if ($healthPath !== null) {
            $params['health_path'] = $healthPath;
        }
        $params += $options;

        /** @var array<string, mixed> */
        return $this->run('app.update', $params)['application'];
    }

    /**
     * app.runtime.status: a Next.js website's two process slots (systemd units), the live one
     * first in 'active_slot'.
     *
     * @return array{state: string, active_slot: string, port: int, memory_mb: int, slots: list<array{slot: string, state: string, pid: int, memory_bytes: int, restarts: int, since: string, port: int, enabled: bool}>}
     */
    public function runtimeStatus(string $slug): array
    {
        /** @var array{state: string, active_slot: string, port: int, memory_mb: int, slots: list<array{slot: string, state: string, pid: int, memory_bytes: int, restarts: int, since: string, port: int, enabled: bool}>} */
        return $this->run('app.runtime.status', ['slug' => $slug]);
    }

    /**
     * app.runtime.restart: restarts a Next.js website without downtime (the other slot starts
     * the live release, passes its health check, then takes the traffic).
     *
     * @return array{restarted: bool, active_slot: string, detail: string}
     */
    public function runtimeRestart(string $slug): array
    {
        /** @var array{restarted: bool, active_slot: string, detail: string} */
        return $this->run('app.runtime.restart', ['slug' => $slug]);
    }

    /**
     * app.env.read: shared/.env with every secret value replaced by ***.
     *
     * @return array{exists: bool, content: string, masked_keys: list<string>}
     */
    public function readEnvironment(string $slug): array
    {
        /** @var array{exists: bool, content: string, masked_keys: list<string>} */
        return $this->run('app.env.read', ['slug' => $slug]);
    }

    /**
     * system.capacity.read: what the server carries against its limits, with warnings.
     *
     * @return array<string, mixed>
     */
    public function capacity(): array
    {
        return $this->run('system.capacity.read');
    }

    /**
     * deploy.run: build a new release and switch to it; reverted automatically when it fails after
     * the switch. Runs for minutes: call it from a queued job or the console, never a web request.
     *
     * @return array<string, mixed> the agent's deployment record
     */
    public function deploy(string $slug, string $ref, bool $migrate, bool $buildAssets, string $trigger): array
    {
        /** @var array<string, mixed> */
        return $this->run('deploy.run', [
            'slug' => $slug, 'ref' => $ref, 'migrate' => $migrate, 'build_assets' => $buildAssets, 'trigger' => $trigger,
        ])['deployment'];
    }

    /**
     * deploy.revert: point current back at a retained release (default: the previous one).
     *
     * @return array<string, mixed> the agent's deployment record
     */
    public function revert(string $slug, ?string $release = null): array
    {
        $params = ['slug' => $slug];
        if ($release !== null) {
            $params['release'] = $release;
        }

        /** @var array<string, mixed> */
        return $this->run('deploy.revert', $params)['deployment'];
    }

    /**
     * @return array{current_release: ?string, releases: list<string>, deployments: list<array<string, mixed>>}
     */
    public function deployments(string $slug, int $limit = 20): array
    {
        /** @var array{current_release: ?string, releases: list<string>, deployments: list<array<string, mixed>>} */
        return $this->run('deploy.list', ['slug' => $slug, 'limit' => $limit]);
    }

    /**
     * @return array{deployment: array<string, mixed>, log: list<string>}
     */
    public function deployment(string $slug, string $deploymentId): array
    {
        /** @var array{deployment: array<string, mixed>, log: list<string>} */
        return $this->run('deploy.read', ['slug' => $slug, 'deployment_id' => $deploymentId]);
    }

    /**
     * app.env.write: replace shared/.env. The content is a secret: masked in the agent's audit log.
     *
     * @return array{bytes: int, refreshed: bool}
     */
    public function writeEnvironment(string $slug, string $content, bool $preserveMasked = false): array
    {
        $params = ['slug' => $slug, 'content' => $content];
        if ($preserveMasked) {
            // Every KEY=*** line keeps its current value (the masked content of app.env.read).
            $params['preserve_masked'] = true;
        }

        /** @var array{bytes: int, refreshed: bool} */
        return $this->run('app.env.write', $params);
    }

    /**
     * @return array{public_key: string, fingerprint: string}
     */
    public function deployKey(string $slug): array
    {
        /** @var array{public_key: string, fingerprint: string} */
        return $this->run('app.deploykey.read', ['slug' => $slug]);
    }

    /**
     * app.git.check: is the repository reachable with the application's deploy key?
     *
     * @return array{reachable: bool, ref: string, commit: ?string, detail: string}
     */
    public function checkRepository(string $slug): array
    {
        /** @var array{reachable: bool, ref: string, commit: ?string, detail: string} */
        return $this->run('app.git.check', ['slug' => $slug]);
    }

    /**
     * db.create: database and MySQL user co_<slug>; the generated password goes to shared/.env
     * and never reaches the panel.
     *
     * @return array{database: string, user: string, env_updated: bool}
     */
    public function createDatabase(string $slug): array
    {
        /** @var array{database: string, user: string, env_updated: bool} */
        return $this->run('db.create', ['slug' => $slug]);
    }

    /**
     * @return array{user: string, env_updated: bool}
     */
    public function rotateDatabasePassword(string $slug): array
    {
        /** @var array{user: string, env_updated: bool} */
        return $this->run('db.rotate', ['slug' => $slug]);
    }

    /**
     * @return array{exists: bool, database: string, user: string, tables: int, size_bytes: int}
     */
    public function databaseStatus(string $slug): array
    {
        /** @var array{exists: bool, database: string, user: string, tables: int, size_bytes: int} */
        return $this->run('db.status', ['slug' => $slug]);
    }

    public function deleteDatabase(string $slug, string $confirm): bool
    {
        return (bool) $this->run('db.delete', ['slug' => $slug, 'confirm' => $confirm])['deleted'];
    }

    /**
     * worker.apply: run exactly $count queue workers (0 removes them) as the application user.
     *
     * @param  list<string>  $queues
     * @return array{count: int, active: int}
     */
    public function applyWorkers(string $slug, int $count, array $queues = []): array
    {
        $params = ['slug' => $slug, 'count' => $count];
        if ($queues !== []) {
            $params['queues'] = $queues;
        }

        /** @var array{count: int, active: int} */
        return $this->run('worker.apply', $params);
    }

    public function restartWorkers(string $slug): int
    {
        return (int) $this->run('worker.restart', ['slug' => $slug])['restarted'];
    }

    /**
     * @return array{workers: list<array{unit: string, active: string}>, scheduler: bool}
     */
    public function workerStatus(string $slug): array
    {
        /** @var array{workers: list<array{unit: string, active: string}>, scheduler: bool} */
        return $this->run('worker.status', ['slug' => $slug]);
    }

    public function applyScheduler(string $slug, bool $enabled): bool
    {
        return (bool) $this->run('scheduler.apply', ['slug' => $slug, 'enabled' => $enabled])['enabled'];
    }

    /**
     * logs.read: the tail of one log of the application, every .env secret value masked.
     *
     * @return array{lines: list<string>, truncated: bool}
     */
    public function readLog(string $slug, string $source, int $lines = 200): array
    {
        /** @var array{lines: list<string>, truncated: bool} */
        return $this->run('logs.read', ['slug' => $slug, 'source' => $source, 'lines' => $lines]);
    }

    /**
     * backup.run: database and shared/ into a backup on this server. Minutes for a large
     * database: call it from a queued job.
     *
     * @return array{id: string, slug: string, created_at: string, database: bool, files: bool, source?: bool, size_bytes: int, sha256: string, location: string}
     */
    public function runBackup(string $slug): array
    {
        /** @var array{id: string, slug: string, created_at: string, database: bool, files: bool, source?: bool, size_bytes: int, sha256: string, location: string} */
        return $this->run('backup.run', ['slug' => $slug])['backup'];
    }

    /**
     * @return list<array{id: string, slug: string, created_at: string, database: bool, files: bool, source?: bool, size_bytes: int, sha256: string, location: string}>
     */
    public function backups(string $slug): array
    {
        return $this->backupList($slug)['backups'];
    }

    /**
     * backup.list with where backups go (V1: local only, off_server false until D-23).
     *
     * @return array{backups: list<array{id: string, slug: string, created_at: string, database: bool, files: bool, source?: bool, size_bytes: int, sha256: string, location: string}>, destination: array{kind: string, off_server: bool}}
     */
    public function backupList(string $slug): array
    {
        /** @var array{backups: list<array{id: string, slug: string, created_at: string, database: bool, files: bool, source?: bool, size_bytes: int, sha256: string, location: string}>, destination: array{kind: string, off_server: bool}} */
        return $this->run('backup.list', ['slug' => $slug]);
    }

    /**
     * backup.restore: replaces the application's database and shared/ with the backup's, after a
     * safety backup of the current state (put back by itself if the restore fails).
     *
     * @return array{restored: bool, database: bool, files: bool, source?: bool, safety_backup?: string, health?: string}
     */
    public function restoreBackup(string $slug, string $backupId, string $confirm): array
    {
        /** @var array{restored: bool, database: bool, files: bool, source?: bool, safety_backup?: string, health?: string} */
        return $this->run('backup.restore', ['slug' => $slug, 'backup_id' => $backupId, 'confirm' => $confirm]);
    }

    /**
     * backup.kept.list: backups kept on the server for websites that no longer exist.
     *
     * @return list<array{slug: string, backups: list<array<string, mixed>>, size_bytes: int}>
     */
    public function keptBackups(): array
    {
        /** @var list<array{slug: string, backups: list<array<string, mixed>>, size_bytes: int}> */
        return $this->run('backup.kept.list')['websites'];
    }

    /**
     * backup.kept.delete: one kept backup of a website that no longer exists, or all of them.
     *
     * @return list<string> the deleted backup ids
     */
    public function deleteKeptBackups(string $slug, ?string $backupId, string $confirm): array
    {
        /** @var list<string> */
        return $this->run('backup.kept.delete', ['slug' => $slug, 'confirm' => $confirm] + ($backupId === null ? [] : ['backup_id' => $backupId]))['deleted'];
    }

    /**
     * app.suspend: every hostname answers 503 with a neutral page; workers and the scheduler stop.
     *
     * @return array{suspended: bool, changed: bool, workers_stopped: bool, scheduler_stopped: bool}
     */
    public function suspendApplication(string $slug, string $confirm): array
    {
        /** @var array{suspended: bool, changed: bool, workers_stopped: bool, scheduler_stopped: bool} */
        return $this->run('app.suspend', ['slug' => $slug, 'confirm' => $confirm]);
    }

    /**
     * app.resume: the site, workers and scheduler as they were before app.suspend.
     *
     * @return array{suspended: bool, changed: bool, workers: int, scheduler: bool}
     */
    public function resumeApplication(string $slug): array
    {
        /** @var array{suspended: bool, changed: bool, workers: int, scheduler: bool} */
        return $this->run('app.resume', ['slug' => $slug]);
    }

    /**
     * backup.delete: removes one backup (the confirmation repeats the slug).
     */
    public function deleteBackup(string $slug, string $backupId, string $confirm): void
    {
        $this->run('backup.delete', ['slug' => $slug, 'backup_id' => $backupId, 'confirm' => $confirm]);
    }

    /**
     * cert.issue: a Cloudflare Origin CA certificate for one hostname (key made on the server),
     * then HTTPS for it; HTTP then only redirects.
     *
     * @return array{hostname: string, method: string, not_after: string}
     */
    public function issueCertificate(string $slug, string $hostname, string $method = 'origin_ca'): array
    {
        /** @var array{hostname: string, method: string, not_after: string} */
        return $this->run('cert.issue', ['slug' => $slug, 'hostname' => $hostname, 'method' => $method]);
    }

    /**
     * tls.status: managed domains, certificates and which hostnames are served over HTTPS.
     *
     * @return array{zones: list<string>, token: string, validity_days: int, renew_before_days: int, certificates: list<array{name: string, names: list<string>, not_before: string, not_after: string, days_left: int, status: string, in_use: bool}>, hostnames: list<array{hostname: string, slug: string, zone: ?string, certificate: ?string, status: string}>, last_run: ?array{at: string, trigger: string, failed: int, results: list<array<string, string>>}}
     */
    public function tlsStatus(): array
    {
        /** @var array{zones: list<string>, token: string, validity_days: int, renew_before_days: int, certificates: list<array{name: string, names: list<string>, not_before: string, not_after: string, days_left: int, status: string, in_use: bool}>, hostnames: list<array{hostname: string, slug: string, zone: ?string, certificate: ?string, status: string}>, last_run: ?array{at: string, trigger: string, failed: int, results: list<array<string, string>>}} */
        return $this->run('tls.status');
    }

    /**
     * tls.zone.add: a managed domain (its certificate for the domain and *.domain is issued first).
     *
     * @return array{at: string, trigger: string, failed: int, results: list<array<string, string>>}
     */
    public function addManagedDomain(string $zone): array
    {
        /** @var array{at: string, trigger: string, failed: int, results: list<array<string, string>>} */
        return $this->run('tls.zone.add', ['zone' => $zone])['run'];
    }

    /**
     * tls.renew: renew what is due, issue what is missing, bring the sites up to date.
     *
     * @return array{at: string, trigger: string, failed: int, results: list<array<string, string>>}
     */
    public function renewCertificates(bool $force = false): array
    {
        /** @var array{at: string, trigger: string, failed: int, results: list<array<string, string>>} */
        return $this->run('tls.renew', $force ? ['force' => true] : []);
    }

    /**
     * tls.zone.remove: stop managing a domain (refused while a website serves a hostname under it).
     */
    public function removeManagedDomain(string $zone): bool
    {
        return (bool) $this->run('tls.zone.remove', ['zone' => $zone, 'confirm' => $zone])['removed'];
    }

    /**
     * dns.zone.connect: verify a Cloudflare token made for this domain only and keep it on the
     * server (root-only). The token is a secret parameter: the agent masks it in its audit log,
     * and it is never returned. Nothing here logs it either.
     *
     * @return array{zone: string, zone_id: string, status: string, name_servers: list<string>}
     */
    public function connectDns(string $zone, #[\SensitiveParameter] string $token): array
    {
        /** @var array{zone: string, zone_id: string, status: string, name_servers: list<string>} */
        return $this->run('dns.zone.connect', ['zone' => $zone, 'token' => $token]);
    }

    public function disconnectDns(string $zone): bool
    {
        return (bool) $this->run('dns.zone.disconnect', ['zone' => $zone])['removed'];
    }

    /**
     * dns.zone.status: for each domain, whether its DNS token works and what Cloudflare says.
     *
     * @param  list<string>  $zones  none: every connected domain
     * @return list<array{zone: string, connected: bool, token: string, zone_id: ?string, status: ?string, name_servers: list<string>}>
     */
    public function dnsStatus(array $zones = []): array
    {
        /** @var list<array{zone: string, connected: bool, token: string, zone_id: ?string, status: ?string, name_servers: list<string>}> */
        return $this->run('dns.zone.status', $zones === [] ? [] : ['zones' => $zones])['zones'];
    }

    /**
     * @return list<array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}>
     */
    public function dnsRecords(string $zone): array
    {
        /** @var list<array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}> */
        return $this->run('dns.records.list', ['zone' => $zone])['records'];
    }

    /**
     * dns.record.set: create or update an address record CloudOps owns (never anyone else's).
     *
     * @return array{action: string, record: array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}}
     */
    public function setDnsRecord(string $zone, string $name, string $type, string $content, bool $proxied = true): array
    {
        /** @var array{action: string, record: array{id: string, type: string, name: string, content: string, proxied: bool, ttl: int, managed: bool}} */
        return $this->run('dns.record.set', ['zone' => $zone, 'name' => $name, 'type' => $type, 'content' => $content, 'proxied' => $proxied]);
    }

    public function deleteDnsRecord(string $zone, string $id): void
    {
        $this->run('dns.record.delete', ['zone' => $zone, 'id' => $id]);
    }

    /**
     * backup.remote.key: a new backup encryption key, or the public recipient of a recovery key
     * typed back (then no identity is returned).
     *
     * @return array{recipient: string, identity?: string}
     */
    public function remoteKey(#[\SensitiveParameter] ?string $identity = null): array
    {
        /** @var array{recipient: string, identity?: string} */
        return $this->run('backup.remote.key', $identity === null ? [] : ['identity' => $identity]);
    }

    /**
     * backup.remote.test: real, scoped requests against the storage (a test object written, read,
     * listed and deleted). $remote holds the credentials: secret parameters, masked by the agent.
     *
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array{steps: list<array{name: string, ok: bool, duration_ms: int}>, bytes: int, duration_ms: int}
     */
    public function remoteTest(#[\SensitiveParameter] array $remote): array
    {
        /** @var array{steps: list<array{name: string, ok: bool, duration_ms: int}>, bytes: int, duration_ms: int} */
        return $this->run('backup.remote.test', $remote);
    }

    /**
     * The connection test with a backup encryption key as well: the test object is encrypted to
     * $recipient and, once read back, decrypted with $identity (a new recovery key, proven before
     * it replaces the current one).
     *
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array{steps: list<array{name: string, ok: bool, duration_ms: int}>, bytes: int, duration_ms: int}
     */
    public function remoteTestKey(#[\SensitiveParameter] array $remote, string $recipient, #[\SensitiveParameter] string $identity): array
    {
        /** @var array{steps: list<array{name: string, ok: bool, duration_ms: int}>, bytes: int, duration_ms: int} */
        return $this->run('backup.remote.test', $remote + ['recipient' => $recipient, 'identity' => $identity]);
    }

    /**
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array<string, mixed> the remote object
     */
    public function remoteUpload(#[\SensitiveParameter] array $remote, string $recipient, string $slug, string $backupId): array
    {
        /** @var array<string, mixed> */
        return $this->run('backup.remote.upload', $remote + ['recipient' => $recipient, 'slug' => $slug, 'backup_id' => $backupId])['object'];
    }

    /**
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array{objects: list<array<string, mixed>>, usage: array{objects: int, bytes: int}}
     */
    public function remoteList(#[\SensitiveParameter] array $remote, ?string $slug = null): array
    {
        /** @var array{objects: list<array<string, mixed>>, usage: array{objects: int, bytes: int}} */
        return $this->run('backup.remote.list', $remote + ($slug === null ? [] : ['slug' => $slug]));
    }

    /**
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array<string, mixed> the remote object, verified
     */
    public function remoteVerify(#[\SensitiveParameter] array $remote, #[\SensitiveParameter] string $identity, string $slug, string $backupId): array
    {
        /** @var array<string, mixed> */
        return $this->run('backup.remote.verify', $remote + ['identity' => $identity, 'slug' => $slug, 'backup_id' => $backupId])['object'];
    }

    /**
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     * @return array<string, mixed> the local backup it became
     */
    public function remoteFetch(#[\SensitiveParameter] array $remote, #[\SensitiveParameter] string $identity, string $slug, string $backupId): array
    {
        /** @var array<string, mixed> */
        return $this->run('backup.remote.fetch', $remote + ['identity' => $identity, 'slug' => $slug, 'backup_id' => $backupId])['backup'];
    }

    /**
     * @param  array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}  $remote
     */
    public function remoteDelete(#[\SensitiveParameter] array $remote, string $slug, string $backupId): void
    {
        $this->run('backup.remote.delete', $remote + ['slug' => $slug, 'backup_id' => $backupId, 'confirm' => $slug]);
    }

    /** The File Manager operations (filesystem.*), run by the agent as the website's own user. */
    public const FILE_OPS = ['list', 'stat', 'read', 'write', 'upload', 'download', 'mkdir', 'rename', 'move', 'copy', 'delete', 'search', 'archive', 'extract', 'detect'];

    /**
     * filesystem.<op> on one area of a website (source, live, storage, logs).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function files(string $op, string $slug, string $area, array $params = []): array
    {
        if (! in_array($op, self::FILE_OPS, true)) {
            throw new \InvalidArgumentException("unknown file operation {$op}");
        }

        return $this->run('filesystem.'.$op, ['slug' => $slug, 'area' => $area] + $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function run(string $operation, array $params = []): array
    {
        $actor = Actor::current();
        try {
            $result = $this->client->call($operation, $params);
        } catch (AgentError $e) {
            AuditEvent::record($actor, $operation, $e->errorCode);
            throw $e;
        } catch (AgentException $e) {
            AuditEvent::record($actor, $operation, 'agent_'.strtolower(class_basename($e)));
            throw $e;
        }
        AuditEvent::record($actor, $operation, 'ok');

        return $result;
    }
}
