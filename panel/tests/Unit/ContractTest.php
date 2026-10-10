<?php

use App\Agent\AgentClient;
use Tests\Support\Contracts;

/*
 * Every operation the panel can send must conform to contracts/. Add a sample here when an
 * operation becomes implemented; the first test fails until you do.
 */
// An off-server storage configuration (Cloudflare R2), as the panel sends it.
const R2 = ['endpoint' => 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', 'bucket' => 'cloudops-backups', 'region' => 'auto',
    'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => '0123456789abcdef0123456789abcdef', 'secret_access_key' => 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789'];

const SAMPLES = [
    'system.prerequisites.read' => [],
    'nginx.hostnames.read' => [],
    'app.list' => [],
    'app.read' => ['slug' => 'shop'],
    'app.create' => [
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null,
        'hostnames' => ['shop.example.com'],
        'repository' => ['url' => 'git@github.com:example/shop.git', 'branch' => 'main'],
    ],
    'app.delete' => ['slug' => 'shop', 'confirm' => 'shop', 'delete_backups' => true],
    'app.env.write' => ['slug' => 'shop', 'content' => "APP_NAME=shop\nAPP_KEY=***\n", 'preserve_masked' => true],
    'app.env.read' => ['slug' => 'shop'],
    'app.hostnames.set' => ['slug' => 'shop', 'hostnames' => ['shop.example.com', 'www.shop.example.com']],
    'app.update' => ['slug' => 'shop', 'repository' => ['url' => 'https://github.com/example/shop.git', 'branch' => 'release'], 'health_path' => '/up'],
    'system.capacity.read' => [],
    'tls.status' => [],
    'tls.zone.add' => ['zone' => 'example.com'],
    'tls.renew' => ['renew_before_days' => 30],
    'app.deploykey.read' => ['slug' => 'shop'],
    'app.git.check' => ['slug' => 'shop'],
    'deploy.run' => ['slug' => 'shop', 'ref' => 'main', 'migrate' => false, 'build_assets' => true, 'trigger' => 'manual'],
    'deploy.revert' => ['slug' => 'shop', 'release' => '20261008T120000Z'],
    'deploy.list' => ['slug' => 'shop', 'limit' => 20],
    'deploy.read' => ['slug' => 'shop', 'deployment_id' => '20261008T120000Z'],
    'db.create' => ['slug' => 'shop'],
    'db.rotate' => ['slug' => 'shop'],
    'db.status' => ['slug' => 'shop'],
    'db.delete' => ['slug' => 'shop', 'confirm' => 'shop'],
    'worker.apply' => ['slug' => 'shop', 'count' => 2, 'queues' => ['default', 'emails']],
    'worker.restart' => ['slug' => 'shop'],
    'worker.status' => ['slug' => 'shop'],
    'scheduler.apply' => ['slug' => 'shop', 'enabled' => true],
    'logs.read' => ['slug' => 'shop', 'source' => 'laravel', 'lines' => 200],
    'backup.run' => ['slug' => 'shop'],
    'backup.list' => ['slug' => 'shop'],
    'backup.restore' => ['slug' => 'shop', 'backup_id' => '20261008T120000Z', 'confirm' => 'shop'],
    'cert.issue' => ['slug' => 'shop', 'hostname' => 'shop.example.com', 'method' => 'origin_ca'],
    'filesystem.list' => ['slug' => 'shop', 'area' => 'source', 'path' => 'app', 'offset' => 0, 'limit' => 200, 'sort' => 'name'],
    'filesystem.stat' => ['slug' => 'shop', 'area' => 'live', 'path' => 'public/index.php'],
    'filesystem.read' => ['slug' => 'shop', 'area' => 'source', 'path' => 'index.php'],
    'filesystem.write' => ['slug' => 'shop', 'area' => 'source', 'path' => 'index.php', 'transfer' => '0123456789abcdef0123456789abcdef', 'expected_sha256' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
    'filesystem.upload' => ['slug' => 'shop', 'area' => 'storage', 'path' => 'app/public/logo.png', 'transfer' => '0123456789abcdef0123456789abcdef', 'overwrite' => false, 'parents' => true],
    'filesystem.download' => ['slug' => 'shop', 'area' => 'logs', 'path' => 'deploy-1.log', 'transfer' => '0123456789abcdef0123456789abcdef'],
    'filesystem.mkdir' => ['slug' => 'shop', 'area' => 'source', 'path' => 'public/images'],
    'filesystem.rename' => ['slug' => 'shop', 'area' => 'source', 'path' => 'about.html', 'name' => 'about-us.html'],
    'filesystem.move' => ['slug' => 'shop', 'area' => 'source', 'paths' => ['about-us.html'], 'to' => 'public'],
    'filesystem.copy' => ['slug' => 'shop', 'area' => 'source', 'paths' => ['public/a.css'], 'to' => 'public'],
    'filesystem.delete' => ['slug' => 'shop', 'area' => 'source', 'paths' => ['old', 'tmp.txt']],
    'filesystem.search' => ['slug' => 'shop', 'area' => 'source', 'path' => '', 'query' => 'kernel'],
    'filesystem.archive' => ['slug' => 'shop', 'area' => 'source', 'paths' => ['app'], 'to' => 'backup.zip'],
    'filesystem.extract' => ['slug' => 'shop', 'area' => 'source', 'path' => 'site.zip', 'to' => 'site', 'overwrite' => false, 'strip_root' => true, 'parents' => true],
    'filesystem.detect' => ['slug' => 'shop', 'area' => 'source', 'path' => ''],
    'backup.delete' => ['slug' => 'shop', 'backup_id' => '20261008T120000Z', 'confirm' => 'shop'],
    'backup.kept.list' => [],
    'backup.kept.delete' => ['slug' => 'oldshop', 'backup_id' => '20261008T120000Z', 'confirm' => 'oldshop'],
    'app.suspend' => ['slug' => 'shop', 'confirm' => 'shop'],
    'app.resume' => ['slug' => 'shop'],
    'app.runtime.status' => ['slug' => 'store'],
    'app.runtime.restart' => ['slug' => 'store'],
    'tls.zone.remove' => ['zone' => 'myshop.com', 'confirm' => 'myshop.com'],
    'dns.zone.connect' => ['zone' => 'myshop.com', 'token' => 'Zt0kenForMyshopOnly_abcdefghijkl'],
    'dns.zone.disconnect' => ['zone' => 'myshop.com'],
    'dns.zone.status' => ['zones' => ['myshop.com']],
    'dns.records.list' => ['zone' => 'myshop.com'],
    'dns.record.set' => ['zone' => 'myshop.com', 'name' => 'www.myshop.com', 'type' => 'A', 'content' => '51.170.131.166', 'proxied' => true],
    'dns.record.delete' => ['zone' => 'myshop.com', 'id' => '0123456789abcdef0123456789abcdef'],
    'backup.remote.key' => [],
    'backup.remote.test' => R2,
    'backup.remote.upload' => R2 + ['recipient' => 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq', 'slug' => 'shop', 'backup_id' => '20261008T120000Z'],
    'backup.remote.list' => R2 + ['slug' => 'shop'],
    'backup.remote.verify' => R2 + ['identity' => 'AGE-SECRET-KEY-1QQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQ', 'slug' => 'shop', 'backup_id' => '20261008T120000Z'],
    'backup.remote.fetch' => R2 + ['identity' => 'AGE-SECRET-KEY-1QQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQ', 'slug' => 'shop', 'backup_id' => '20261008T120000Z'],
    'backup.remote.delete' => R2 + ['slug' => 'shop', 'backup_id' => '20261008T120000Z', 'confirm' => 'shop'],
];

it('accepts an upload website without a repository and a Git website only with one', function () {
    $base = ['slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'hostnames' => ['shop.example.com']];
    $repo = ['repository' => ['url' => 'https://github.com/example/shop.git', 'branch' => 'main']];
    expect(Contracts::params('app.create', $base + ['source' => 'upload']))->toBeTrue()
        ->and(Contracts::params('app.create', $base + $repo))->toBeTrue()
        ->and(Contracts::params('app.create', $base + ['source' => 'git'] + $repo))->toBeTrue()
        ->and(Contracts::params('app.create', $base))->toBeFalse()
        ->and(Contracts::params('app.create', $base + ['source' => 'upload'] + $repo))->toBeFalse()
        ->and(Contracts::params('app.create', $base + ['source' => 'ftp']))->toBeFalse();
});

it('accepts the options of each website type', function () {
    $base = ['slug' => 'site', 'php_version' => '8.3', 'hostnames' => ['site.example.com'], 'repository' => ['url' => 'https://github.com/example/site.git', 'branch' => 'main']];
    expect(Contracts::params('app.create', $base + ['type' => 'static', 'document_root' => 'dist', 'spa_fallback' => true]))->toBeTrue()
        ->and(Contracts::params('app.create', $base + ['type' => 'static', 'document_root' => 'out']))->toBeTrue()
        ->and(Contracts::params('app.create', $base + ['type' => 'nextjs', 'memory_mb' => 1024]))->toBeTrue()
        ->and(Contracts::params('app.create', $base + ['type' => 'nextjs', 'memory_mb' => 300]))->toBeFalse()
        ->and(Contracts::params('app.create', $base + ['type' => 'node', 'memory_mb' => 512, 'health_path' => '/api/health']))->toBeTrue()
        ->and(Contracts::params('app.create', $base + ['type' => 'static', 'document_root' => '../etc']))->toBeFalse()
        ->and(Contracts::params('app.create', $base + ['type' => 'django']))->toBeFalse()
        ->and(Contracts::params('app.update', ['slug' => 'site', 'document_root' => 'build', 'spa_fallback' => false]))->toBeTrue()
        ->and(Contracts::params('app.update', ['slug' => 'site', 'memory_mb' => 2048]))->toBeTrue()
        ->and(Contracts::params('logs.read', ['slug' => 'site', 'source' => 'runtime', 'lines' => 100]))->toBeTrue();
});

it('has a sample for every implemented operation', function () {
    $implemented = array_column(array_filter(Contracts::operations(), fn (array $op): bool => $op['status'] === 'implemented'), 'name');
    expect(array_values(array_diff($implemented, array_keys(SAMPLES))))->toBe([]);
});

it('builds contract-valid requests', function () {
    foreach (SAMPLES as $op => $params) {
        $request = AgentClient::buildRequest($op, $params);
        expect(Contracts::request($request))->toBeTrue("envelope of {$op}")
            ->and(Contracts::params($op, $request['params']))->toBeTrue("params of {$op}");
    }
});

it('loads contracts that reject hostile requests', function () {
    expect(Contracts::params('app.create', [
        'slug' => '../../etc/nginx', 'type' => 'laravel', 'php_version' => '8.3',
        'hostnames' => ['a.example.com'], 'repository' => ['url' => 'https://github.com/a/b.git', 'branch' => 'main'],
    ]))->toBeFalse()
        ->and(Contracts::request(['v' => 1, 'id' => 'x', 'op' => 'shell execute', 'params' => (object) []]))->toBeFalse();
});

it('accepts the connection test with a new recovery key, and only a well-formed one', function () {
    $key = ['recipient' => 'age1'.str_repeat('q', 58), 'identity' => 'AGE-SECRET-KEY-1'.str_repeat('Q', 58)];
    expect(Contracts::params('backup.remote.test', R2 + $key))->toBeTrue()
        ->and(Contracts::params('backup.remote.test', R2 + ['recipient' => 'age1../x', 'identity' => $key['identity']]))->toBeFalse()
        ->and(Contracts::params('backup.remote.test', R2 + ['recipient' => $key['recipient'], 'identity' => 'not a key']))->toBeFalse();
});
