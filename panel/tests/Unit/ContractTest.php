<?php

use App\Agent\AgentClient;
use Tests\Support\Contracts;

/*
 * Every operation the panel can send must conform to contracts/. Add a sample here when an
 * operation becomes implemented; the first test fails until you do.
 */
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
];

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
