<?php

use App\Models\Application;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('has the CloudOps tables', function () {
    foreach (['servers', 'applications', 'hostnames', 'deployments', 'audit_events'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }
});

it('has a server identity from the first migration', function () {
    expect(Server::query()->count())->toBe(1)
        ->and(Server::query()->value('agent_socket'))->toBe('/run/cloudops/agent.sock');
});

it('stores a version-aware application with an optional node version', function () {
    $app = Server::query()->sole()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null,
        'repository_url' => 'https://github.com/example/shop.git', 'repository_branch' => 'main',
    ]);
    $app->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);

    $fresh = Application::query()->with('hostnames')->sole();
    expect($fresh->php_version)->toBe('8.3')
        ->and($fresh->node_version)->toBeNull()
        ->and($fresh->hostnames->first()?->is_primary)->toBeTrue();
});
