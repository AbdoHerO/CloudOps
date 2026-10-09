<?php

use App\Agent\Agent;
use App\Domains\DnsCheck;
use App\Domains\DomainChecker;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\BackupStorage;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

/*
 * Renders every panel page with realistic sample data and the built assets, into
 * CLOUDOPS_UI_SNAPSHOTS/<page>.html, for screenshots and visual review (scripts/ui-snapshots.mjs explains the steps).
 * Skipped unless that variable names a directory; it checks nothing a page test does not.
 */

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function previewAnswer(string $operation, array $params): array
{
    $slug = (string) ($params['slug'] ?? 'shop');
    $app = fn (array $o = []) => $o + [
        'slug' => $slug, 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null,
        'hostnames' => ['shop.abdocloud.com', 'www.myshop.example'], 'document_root' => 'public', 'health_path' => '/up',
        'repository' => ['url' => 'git@github.com:acme/shop.git', 'branch' => 'main'], 'linux_user' => "co-{$slug}",
        'created_at' => '2026-10-01T09:00:00Z', 'current_release' => '20261009T081500Z',
        'database' => ['name' => "co_{$slug}", 'user' => "co_{$slug}"], 'workers' => ['count' => 2, 'queues' => ['default']], 'scheduler' => true,
        'tls' => ['shop.abdocloud.com' => ['certificate' => 'zone-abdocloud.com', 'not_after' => '2027-10-08T00:00:00Z']],
    ];

    return match ($operation) {
        'system.prerequisites.read' => ['ready' => true, 'agent_version' => '0.9.2', 'os' => ['id' => 'ubuntu', 'version_id' => '24.04', 'arch' => 'aarch64', 'supported' => true],
            'checks' => [
                ['name' => 'nginx', 'status' => 'ok', 'required' => true, 'detail' => '1.24.0, bridge installed'],
                ['name' => 'php8.3-fpm', 'status' => 'ok', 'required' => true, 'detail' => 'installed'],
                ['name' => 'mysql', 'status' => 'ok', 'required' => true, 'detail' => '8.0.43'],
                ['name' => 'composer', 'status' => 'ok', 'required' => true, 'detail' => '2.8.12'],
                ['name' => 'node', 'status' => 'ok', 'required' => false, 'detail' => '22.11.0'],
            ]],
        'nginx.hostnames.read' => ['hostnames' => [
            ['hostname' => 'shop.abdocloud.com', 'owner' => 'cloudops', 'file' => '/etc/cloudops/nginx/sites/shop.conf', 'slug' => 'shop'],
            ['hostname' => 'blog.abdocloud.com', 'owner' => 'cloudops', 'file' => '/etc/cloudops/nginx/sites/blog.conf', 'slug' => 'blog'],
        ]],
        'system.capacity.read' => RecordingAgent::capacitySample(3),
        'backup.remote.list' => ['objects' => array_map(fn (string $id): array => ['slug' => $slug, 'id' => $id, 'created_at' => substr($id, 0, 4).'-'.substr($id, 4, 2).'-'.substr($id, 6, 2).'T03:30:00Z',
            'uploaded_at' => substr($id, 0, 4).'-'.substr($id, 4, 2).'-'.substr($id, 6, 2).'T03:31:00Z', 'size_bytes' => 19137024, 'sha256' => str_repeat('c', 64), 'database' => true, 'files' => true,
            'complete' => true, 'key' => "cloudops/always-free-arm/backups/{$slug}/{$id}.tar.age"], ['20261009T033000Z', '20261008T033000Z', '20261001T033000Z']), 'usage' => ['objects' => 8, 'bytes' => 76548096]],
        'dns.zone.status' => ['zones' => array_map(fn (string $z): array => $z === 'abdocloud.com'
            ? ['zone' => $z, 'connected' => true, 'token' => 'ok', 'zone_id' => str_repeat('a', 32), 'status' => 'active', 'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']]
            : ['zone' => $z, 'connected' => false, 'token' => 'missing', 'zone_id' => null, 'status' => null, 'name_servers' => []], (array) ($params['zones'] ?? []))],
        'dns.records.list' => ['zone' => 'abdocloud.com', 'records' => [
            ['id' => str_repeat('1', 32), 'type' => 'A', 'name' => 'abdocloud.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => false],
            ['id' => str_repeat('2', 32), 'type' => 'A', 'name' => 'blog.abdocloud.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => true],
            ['id' => str_repeat('3', 32), 'type' => 'MX', 'name' => 'abdocloud.com', 'content' => 'route1.mx.cloudflare.net', 'proxied' => false, 'ttl' => 1, 'managed' => false],
            ['id' => str_repeat('4', 32), 'type' => 'A', 'name' => 'shop.abdocloud.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => true],
            ['id' => str_repeat('5', 32), 'type' => 'TXT', 'name' => 'abdocloud.com', 'content' => 'v=spf1 include:_spf.mx.cloudflare.net ~all', 'proxied' => false, 'ttl' => 1, 'managed' => false],
        ]],
        'tls.status' => RecordingAgent::tlsStatusSample([
            ['hostname' => 'shop.abdocloud.com', 'slug' => 'shop', 'zone' => 'abdocloud.com', 'certificate' => 'zone-abdocloud.com', 'status' => 'https'],
            ['hostname' => 'blog.abdocloud.com', 'slug' => 'blog', 'zone' => 'abdocloud.com', 'certificate' => 'zone-abdocloud.com', 'status' => 'https'],
            ['hostname' => 'www.myshop.example', 'slug' => 'shop', 'zone' => null, 'certificate' => null, 'status' => 'http'],
        ], ['at' => '2026-10-09T03:10:00Z', 'trigger' => 'timer', 'failed' => 0, 'results' => [
            ['certificate' => 'zone-abdocloud.com', 'action' => 'valid', 'detail' => '364 days left'],
            ['application' => 'shop', 'action' => 'site_updated', 'detail' => 'shop.abdocloud.com over HTTPS'],
        ]]),
        'app.read' => ['application' => $slug === 'blog' ? $app(['type' => 'php', 'hostnames' => ['blog.abdocloud.com'], 'current_release' => null, 'database' => null,
            'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false, 'tls' => ['blog.abdocloud.com' => ['certificate' => 'zone-abdocloud.com', 'not_after' => '2027-10-08T00:00:00Z']]]) : $app()],
        'deploy.list' => $slug === 'blog' ? ['current_release' => null, 'releases' => [], 'deployments' => []] : ['current_release' => '20261009T081500Z', 'releases' => ['20261006T101000Z', '20261007T163000Z', '20261008T120000Z', '20261009T081500Z'], 'deployments' => []],
        'app.deploykey.read' => ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl cloudops-shop', 'fingerprint' => 'SHA256:Hq3x9m0sQe2b4Jt7Yw1uP6vR8kLzN5cD0aF3gH7jK2'],
        'db.status' => ['exists' => true, 'database' => "co_{$slug}", 'user' => "co_{$slug}", 'tables' => 24, 'size_bytes' => 18874368],
        'worker.status' => ['workers' => [['unit' => "cloudops-{$slug}-worker@1.service", 'active' => 'active'], ['unit' => "cloudops-{$slug}-worker@2.service", 'active' => 'active']], 'scheduler' => true],
        'logs.read' => ['lines' => [
            '[2026-10-09 08:15:42] production.INFO: Order 1042 paid {"amount":"49.00"}',
            '[2026-10-09 08:16:03] production.INFO: Mail sent to customer #1042',
            '[2026-10-09 08:21:17] production.WARNING: Slow query (1.2 s) on products listing',
            '[2026-10-09 08:30:00] production.INFO: Scheduled: sitemap regenerated',
        ], 'truncated' => false],
        'backup.list' => ['backups' => [
            ['id' => '20261009T033000Z', 'slug' => $slug, 'created_at' => '2026-10-09T03:30:00Z', 'database' => true, 'files' => true, 'size_bytes' => 9437184, 'sha256' => str_repeat('3f9a', 16), 'location' => 'local'],
            ['id' => '20261008T033000Z', 'slug' => $slug, 'created_at' => '2026-10-08T03:30:00Z', 'database' => true, 'files' => true, 'size_bytes' => 9123840, 'sha256' => str_repeat('a71c', 16), 'location' => 'local'],
        ], 'destination' => ['kind' => 'local', 'off_server' => false]],
        'app.env.read' => ['exists' => true, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD', 'MAIL_PASSWORD'], 'content' => "APP_NAME=Shop\nAPP_ENV=production\nAPP_KEY=***\nAPP_DEBUG=false\nAPP_URL=https://shop.abdocloud.com\n\nDB_CONNECTION=mysql\nDB_HOST=localhost\nDB_DATABASE=co_shop\nDB_USERNAME=co_shop\nDB_PASSWORD=***\n\nMAIL_MAILER=smtp\nMAIL_HOST=smtp.example.com\nMAIL_PASSWORD=***\nQUEUE_CONNECTION=database\n"],
        'deploy.read' => ['deployment' => [], 'log' => ['08:15:00 == fetch', '08:15:02 HEAD is now at 4e1c2d9 Add checkout page', '08:15:03 == composer', '08:15:21 Generating optimized autoload files', '08:15:22 == npm_build', '08:15:38 ✓ built in 4.12s', '08:15:41 == switch', '08:15:42 live: 20261009T081500Z']],
        'filesystem.list' => $slug === 'blog'
            ? ['area' => 'source', 'path' => '', 'exists' => false, 'entries' => [], 'total' => 0, 'truncated' => false]
            : ['area' => (string) $params['area'], 'path' => (string) ($params['path'] ?? ''), 'exists' => true, 'total' => 9, 'offset' => 0, 'limit' => 200, 'truncated' => false, 'entries' => [
                ['name' => 'Console', 'type' => 'dir', 'size' => 0, 'modified' => '2026-10-08T12:00:00Z', 'mode' => '0750'],
                ['name' => 'Http', 'type' => 'dir', 'size' => 0, 'modified' => '2026-10-09T08:15:00Z', 'mode' => '0750'],
                ['name' => 'Models', 'type' => 'dir', 'size' => 0, 'modified' => '2026-10-07T16:30:00Z', 'mode' => '0750'],
                ['name' => '.env', 'type' => 'file', 'size' => 1024, 'modified' => '2026-10-09T08:15:00Z', 'mode' => '0600', 'protected' => true],
                ['name' => 'helpers.php', 'type' => 'file', 'size' => 4210, 'modified' => '2026-10-09T08:15:00Z', 'mode' => '0640', 'editable' => true],
                ['name' => 'logo.png', 'type' => 'file', 'size' => 48211, 'modified' => '2026-10-06T10:10:00Z', 'mode' => '0640'],
                ['name' => 'release-notes.md', 'type' => 'file', 'size' => 1800, 'modified' => '2026-10-05T09:00:00Z', 'mode' => '0640', 'editable' => true],
                ['name' => 'site-backup.zip', 'type' => 'file', 'size' => 9437184, 'modified' => '2026-10-04T18:20:00Z', 'mode' => '0640'],
                ['name' => 'storage', 'type' => 'link', 'size' => 18, 'modified' => '2026-10-09T08:15:00Z', 'mode' => '0777', 'target' => '../../shared/storage'],
            ]],
        'filesystem.read' => ['path' => (string) $params['path'], 'size' => 612, 'modified' => '2026-10-09T08:15:00Z', 'sha256' => str_repeat('ab', 32),
            'content' => implode("\n", ['<?php', '', 'namespace App\Http;', '', 'use Illuminate\Foundation\Http\Kernel as HttpKernel;', '', '/**',
                " * The application's HTTP kernel.", ' */', 'class Kernel extends HttpKernel', '{', '    protected $middleware = [',
                '        \App\Http\Middleware\TrustProxies::class,', '        \Illuminate\Http\Middleware\HandleCors::class,', '    ];', '',
                '    public function greet(string $name): string', '    {', '        return "Hello, {$name}!";', '    }', '}', ''])],
        default => throw new RuntimeException("preview: no sample for {$operation}"),
    };
}

it('renders every page for visual review', function () {
    $out = (string) getenv('CLOUDOPS_UI_SNAPSHOTS');
    $this->withVite();
    app()->instance(Agent::class, new class extends Agent
    {
        public function __construct() {}

        protected function run(string $operation, array $params = []): array
        {
            return previewAnswer($operation, $params);
        }
    });

    $server = Server::query()->firstOrFail();
    $shop = $server->applications()->create(['slug' => 'shop', 'name' => 'Shop', 'type' => 'laravel', 'php_version' => '8.3',
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main', 'health_path' => '/up',
        'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed', 'current_release' => '20261009T081500Z']);
    $shop->hostnames()->create(['hostname' => 'shop.abdocloud.com', 'is_primary' => true]);
    $shop->hostnames()->create(['hostname' => 'www.myshop.example', 'is_primary' => false]);
    $blog = $server->applications()->create(['slug' => 'blog', 'name' => 'Company blog', 'type' => 'php', 'php_version' => '8.3',
        'repository_url' => 'https://github.com/acme/blog.git', 'repository_branch' => 'main', 'health_path' => '/',
        'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created']);
    $blog->hostnames()->create(['hostname' => 'blog.abdocloud.com', 'is_primary' => true]);
    $shop->healthChecks()->create(['healthy' => true, 'http_status' => 200, 'response_ms' => 84, 'workers_expected' => 2, 'workers_active' => 2, 'checked_at' => now()->subMinutes(3)]);

    $user = User::factory()->create(['name' => 'Abdo', 'email' => 'owner@example.com']);
    $main = HostingAccount::query()->create(['name' => 'Main']);
    $client = HostingAccount::query()->create(['name' => 'Atlas Travel']);
    $main->users()->attach($user->id, ['role' => 'owner']);
    $shop->update(['hosting_account_id' => $main->id]);
    $blog->update(['hosting_account_id' => $client->id]);
    foreach ([['Sara Benali', 'sara@atlas.example', 'owner'], ['Youssef', 'dev@atlas.example', 'developer'], ['Accounting', 'books@atlas.example', 'viewer']] as [$n, $e, $r]) {
        $client->users()->attach(User::factory()->create(['name' => $n, 'email' => $e, 'is_admin' => false])->id, ['role' => $r]);
    }
    $steps = fn (string $last = 'ok') => collect(['fetch', 'validate', 'link_shared', 'environment', 'composer', 'npm_ci', 'npm_build', 'migrate', 'optimize', 'pre_switch_health', 'switch'])
        ->map(fn ($s, $i) => ['name' => $s, 'status' => $s === 'migrate' ? 'skipped' : ($i === 10 ? $last : 'ok'), 'duration_ms' => [1800, 200, 100, 300, 17400, 9100, 15800, 0, 2100, 900, 400][$i], 'detail' => $s === 'fetch' ? '4e1c2d9 Add checkout page' : ''])->all();
    foreach ([
        ['20261006T101000Z', 'successful', "user:{$user->id}", '2026-10-06 10:10:00', '2026-10-06 10:11:02', 'manual'],
        ['20261007T163000Z', 'failed', 'webhook:github', '2026-10-07 16:30:00', '2026-10-07 16:30:41', 'webhook'],
        ['20261008T120000Z', 'successful', 'webhook:github', '2026-10-08 12:00:00', '2026-10-08 12:00:49', 'webhook'],
        ['20261009T081500Z', 'successful', "user:{$user->id}", '2026-10-09 08:15:00', '2026-10-09 08:15:42', 'manual'],
    ] as [$release, $status, $by, $start, $end, $trigger]) {
        $shop->deployments()->create(['status' => $status, 'trigger' => $trigger, 'ref' => 'main', 'release' => $release, 'commit' => '4e1c2d9a8b7f',
            'requested_by' => $by, 'started_at' => $start, 'finished_at' => $end, 'agent_deployment_id' => $release, 'steps' => $steps($status === 'failed' ? 'failed' : 'ok'),
            'error_step' => $status === 'failed' ? 'composer' : null, 'error_message' => $status === 'failed' ? 'composer install exited 2: your requirements could not be resolved' : null]);
    }
    $latest = Deployment::query()->latest('id')->firstOrFail();
    $shop->backupRuns()->create(['kind' => 'backup', 'status' => 'successful', 'backup_id' => '20261009T033000Z', 'requested_by' => 'scheduler', 'message' => 'database and files, 9.0 MiB']);
    $running = HostingJob::query()->create(['type' => 'domain.secure', 'status' => 'running', 'resource' => 'example.org', 'stage' => 'Issuing the certificate for example.org and *.example.org',
        'progress' => 40, 'params' => ['zone' => 'example.org'], 'requested_by' => "user:{$user->id}", 'started_at' => now()->subSeconds(12)]);
    $failed = HostingJob::query()->create(['type' => 'certificate.issue', 'application_id' => $shop->id, 'status' => 'failed', 'resource' => 'www.myshop.example',
        'error' => 'HTTPS could not be enabled for www.myshop.example. It cannot be done in the current state.', 'error_detail' => 'precondition_failed: www.myshop.example is not under a managed domain',
        'params' => ['hostname' => 'www.myshop.example'], 'requested_by' => "user:{$user->id}", 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(5)->addSeconds(3)]);

    $importId = str_repeat('ab', 16);
    Cache::put("import.{$importId}", ['user' => $user->id, 'name' => 'shop-main.zip', 'size' => 2457600, 'inspection' => [
        'type' => 'laravel', 'document_root' => 'public', 'root' => 'shop-main', 'php' => '^8.2', 'framework' => '^12.0', 'name' => 'shop',
        'composer' => true, 'package_json' => true, 'env_example' => true, 'database' => true, 'exposed_secrets' => ['.env'], 'entries' => 1342, 'bytes' => 9876543,
        'notes' => ['node_modules/ is included: it is rebuilt on the server anyway, a smaller ZIP without it uploads faster.'],
    ]]);
    foreach ([['website.create', 'Created the website shop (shop.abdocloud.com, www.myshop.example, from Git)', 'ok'], ['database.create', 'Created the database co_shop', 'ok'],
        ['deploy.start', 'Started deployment #4', 'ok'], ['deploy.finish', 'Deployment #4 is online', 'ok'], ['files.upload', 'Uploaded public/img/logo.png (47 KB)', 'ok'],
        ['env.set', 'Set the setting MAIL_HOST', 'ok'], ['files.edit', 'Edited app/Http/Kernel.php (Website files)', 'ok'],
        ['job.certificate.issue', 'HTTPS could not be enabled for www.myshop.example. It cannot be done in the current state.', 'failed']] as [$action, $summary, $outcome]) {
        ActivityEntry::query()->create(['application_id' => $shop->id, 'website' => 'shop', 'user_id' => $user->id, 'actor' => "user:{$user->id}",
            'action' => $action, 'summary' => $summary, 'outcome' => $outcome, 'ip' => '203.0.113.7']);
    }
    ActivityEntry::query()->create(['actor' => "user:{$user->id}", 'user_id' => $user->id, 'action' => 'auth.signin', 'summary' => 'Signed in', 'ip' => '203.0.113.7']);
    config(['cloudops.server.public_ip' => '51.170.131.166']);
    app()->bind(DomainChecker::class, fn ($app) => new DomainChecker($app->make(Agent::class), new DnsCheck(fn (): array => []),
        fn (string $d): array => $d === 'abdocloud.com' ? ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'] : ['ns1.registrar.example', 'ns2.registrar.example']));
    Domain::query()->create(['hosting_account_id' => $main->id, 'name' => 'abdocloud.com', 'dns_connected' => true, 'verified_at' => now()]);
    Domain::query()->create(['hosting_account_id' => $client->id, 'name' => 'myshop.example', 'status' => 'cloudflare_error',
        'message' => 'The domain uses other nameservers (ns1.registrar.example, ns2.registrar.example).', 'checked_at' => now()->subMinutes(12)]);
    BackupStorage::query()->create(['provider' => 'r2', 'account_id' => str_repeat('a', 32), 'endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com',
        'bucket' => 'cloudops-backups', 'region' => 'auto', 'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'access_key_hint' => '8f90',
        'secret_access_key' => str_repeat('s', 64), 'enabled' => true, 'connected_at' => now()->subDay(), 'last_test_at' => now()->subHours(3), 'last_test_ok' => true,
        'last_test_message' => 'a 64 KiB test object was written, read back with a matching SHA-256, listed and deleted in 0.9 s.', 'last_upload_at' => now()->subHours(2),
        'recipient' => 'age1'.str_repeat('q', 58), 'identity' => 'AGE-SECRET-KEY-1'.str_repeat('Q', 58), 'key_created_at' => now()->subDay(), 'key_confirmed_at' => now()->subDay(),
        'usage_bytes' => 76548096, 'usage_objects' => 8, 'usage_checked_at' => now()->subMinutes(5), 'ops_month' => now()->format('Y-m'), 'class_a_ops' => 412, 'class_b_ops' => 1290]);
    $save = function (string $name, string $html) use ($out) {
        file_put_contents("{$out}/{$name}.html", $html);
    };
    $save('login', $this->get('/login')->assertOk()->getContent());
    $this->actingAs($user);
    foreach ([
        'dashboard' => '/', 'websites' => '/applications', 'create' => '/applications/create', 'overview' => '/applications/shop',
        'overview-new' => '/applications/blog', 'deployments' => '/applications/shop/deployments', 'deployment' => "/deployments/{$latest->id}",
        'domains' => '/applications/shop/domains', 'environment' => '/applications/shop/environment', 'database' => '/applications/shop/database',
        'workers' => '/applications/shop/workers', 'logs' => '/applications/shop/logs', 'backups' => '/applications/shop/backups',
        'settings' => '/applications/shop/settings', 'https' => '/https', 'activity' => '/activity',
        'job-running' => "/jobs/{$running->id}", 'job-failed' => "/jobs/{$failed->id}",
        'files' => '/applications/shop/files?area=source&path=app', 'files-empty' => '/applications/blog/files',
        'editor' => '/applications/shop/files/edit?area=source&path=app/Http/Kernel.php',
        'import' => '/applications/import', 'import-review' => '/applications/import/'.$importId, 'audit' => '/activity/log', 'accounts' => '/accounts',
        'domains-list' => '/domains', 'storage' => '/settings/backup-storage', 'domain' => '/domains/abdocloud.com', 'domain-new' => '/domains/myshop.example',
    ] as $name => $url) {
        $save($name, $this->get($url)->assertOk()->getContent());
    }
})->skip(fn () => ! is_dir((string) getenv('CLOUDOPS_UI_SNAPSHOTS')), 'set CLOUDOPS_UI_SNAPSHOTS to a directory to render the pages');
