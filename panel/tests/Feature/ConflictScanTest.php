<?php

use App\Agent\Agent;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Server;
use App\Monitoring\ConflictScanner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
    $shop->hostnames()->create(['hostname' => 'www.shop.example.com', 'is_primary' => false]);
});

function prerequisites(string $include = 'ok'): array
{
    return ['ready' => true, 'agent_version' => '0.7.0', 'os' => ['id' => 'ubuntu', 'version_id' => '24.04', 'arch' => 'aarch64', 'supported' => true], 'checks' => [
        ['name' => 'nginx.active', 'status' => 'ok', 'required' => true, 'detail' => 'nginx.service'],
        ['name' => 'nginx.cloudops_include', 'status' => $include, 'required' => false, 'detail' => '/etc/nginx/conf.d/zz-cloudops.conf'],
    ]];
}

it('finds nothing when every hostname is served once, by its own site', function () {
    $site = '/etc/cloudops/nginx/sites/shop.conf';
    $this->agent->answer('nginx.hostnames.read', ['hostnames' => [
        // an HTTPS site: the redirect server and the 443 server are one file
        ['hostname' => 'shop.example.com', 'owner' => 'cloudops', 'file' => $site, 'slug' => 'shop'],
        ['hostname' => 'shop.example.com', 'owner' => 'cloudops', 'file' => $site, 'slug' => 'shop'],
        ['hostname' => 'www.shop.example.com', 'owner' => 'cloudops', 'file' => $site, 'slug' => 'shop'],
        ['hostname' => 'jenkins.example.org', 'owner' => 'cloudforge', 'file' => '/etc/nginx/conf.d/cloudforge-jenkins.example.org.conf'],
    ]])->answer('system.prerequisites.read', prerequisites());

    expect(app(ConflictScanner::class)->scan())->toBe([]);
});

it('reports a hostname served twice, a hostname not served and a missing include', function () {
    $this->agent->answer('nginx.hostnames.read', ['hostnames' => [
        ['hostname' => 'shop.example.com', 'owner' => 'cloudops', 'file' => '/etc/cloudops/nginx/sites/shop.conf', 'slug' => 'shop'],
        ['hostname' => 'shop.example.com', 'owner' => 'cloudforge', 'file' => '/etc/nginx/conf.d/cloudforge-shop.example.com.conf'],
    ]])->answer('system.prerequisites.read', prerequisites('info'));

    $findings = app(ConflictScanner::class)->scan();

    expect($findings)->toHaveCount(3)
        ->and($findings[0])->toContain('shop.example.com is served by more than one configuration')
        ->and($findings[1])->toBe('www.shop.example.com (shop) is not served by its CloudOps site')
        ->and($findings[2])->toContain('nginx.cloudops_include');
});

it('runs hourly, audits the result and exits 1 on findings', function () {
    $this->agent->answer('nginx.hostnames.read', ['hostnames' => []])->answer('system.prerequisites.read', prerequisites());
    $this->artisan('cloudops:scan')->expectsOutputToContain('not served by its CloudOps site')->assertExitCode(1);
    expect(AuditEvent::query()->where('operation', 'panel.scan')->value('outcome'))->toBe('findings:2');

    $scan = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'cloudops:scan'));
    expect($scan?->expression)->toBe('0 * * * *');
});
