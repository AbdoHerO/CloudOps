<?php

use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const HOOK_SECRET = 'a-test-webhook-secret-of-sufficient-length';

beforeEach(function () {
    Queue::fake();
    Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => HOOK_SECRET, 'status' => 'created',
    ]);
});

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function githubPush(array $payload = [], array $headers = [], ?string $secret = HOOK_SECRET, string $slug = 'shop'): TestResponse
{
    $body = json_encode($payload + ['ref' => 'refs/heads/main', 'after' => str_repeat('a', 40)]);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_GITHUB_DELIVERY' => 'd-'.bin2hex(random_bytes(6))];
    if ($secret !== null) {
        $server['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', (string) $body, $secret);
    }
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', "/hooks/github/{$slug}", [], [], [], $server, (string) $body);
}

it('queues a deployment for a signed push to the application branch', function () {
    githubPush()->assertStatus(202)->assertJson(['message' => 'deployment queued']);

    $deployment = Deployment::query()->sole();
    expect($deployment->status)->toBe('pending')
        ->and($deployment->trigger)->toBe('webhook')
        ->and($deployment->ref)->toBe('main')
        ->and($deployment->migrate)->toBeFalse()
        ->and(WebhookDelivery::query()->value('outcome'))->toBe('queued');
    Queue::assertPushedOn('deployments', RunDeployment::class, fn (RunDeployment $job) => $job->deploymentId === $deployment->id);
});

it('rejects a bad signature, a missing signature and an unknown application identically', function () {
    githubPush(secret: 'not-the-secret')->assertStatus(403)->assertExactJson(['message' => 'invalid signature']);
    githubPush(secret: null)->assertStatus(403)->assertExactJson(['message' => 'invalid signature']);
    githubPush(headers: ['X-Hub-Signature-256' => 'sha1=0123'])->assertStatus(403);
    githubPush(slug: 'nosuchapp')->assertStatus(403)->assertExactJson(['message' => 'invalid signature']);

    expect(Deployment::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0); // nothing is recorded before the signature is verified
    Queue::assertNothingPushed();
});

it('refuses a replayed delivery', function () {
    githubPush(headers: ['X-GitHub-Delivery' => 'same-delivery'])->assertStatus(202);
    githubPush(headers: ['X-GitHub-Delivery' => 'same-delivery'])->assertStatus(200)->assertJson(['message' => 'duplicate delivery ignored']);

    expect(Deployment::query()->count())->toBe(1);
    Queue::assertPushed(RunDeployment::class, 1);
});

it('ignores other branches, branch deletions, other events and answers pings', function () {
    githubPush(['ref' => 'refs/heads/feature'])->assertStatus(202)->assertJson(['message' => 'push to another branch ignored']);
    githubPush(['deleted' => true, 'after' => str_repeat('0', 40)])->assertStatus(202)->assertJson(['message' => 'branch deletion ignored']);
    githubPush(headers: ['X-GitHub-Event' => 'issues'])->assertStatus(202)->assertJson(['message' => 'event ignored']);
    githubPush(headers: ['X-GitHub-Event' => 'ping'])->assertStatus(200)->assertJson(['message' => 'pong']);

    expect(Deployment::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->pluck('outcome')->sort()->values()->all())
        ->toBe(['ignored_branch', 'ignored_deletion', 'ignored_event', 'ping']);
    Queue::assertNothingPushed();
});

it('runs migrations from a webhook only when the owner turned them on', function () {
    Application::query()->where('slug', 'shop')->update(['migrate_on_deploy' => true]);
    githubPush()->assertStatus(202);

    expect(Deployment::query()->sole()->migrate)->toBeTrue();
});

it('accepts GitLab pushes with the secret token only', function () {
    $body = (string) json_encode(['ref' => 'refs/heads/main', 'after' => str_repeat('b', 40)]);
    $send = fn (string $token) => $this->call('POST', '/hooks/gitlab/shop', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITLAB_EVENT' => 'Push Hook',
        'HTTP_X_GITLAB_EVENT_UUID' => 'g-'.bin2hex(random_bytes(6)), 'HTTP_X_GITLAB_TOKEN' => $token,
    ], $body);

    $send('wrong-token')->assertStatus(403);
    $send('')->assertStatus(403);
    $send(HOOK_SECRET)->assertStatus(202);

    expect(Deployment::query()->sole()->requested_by)->toBe('webhook:gitlab');
});

it('accepts POST only, no other provider, and bounded payloads', function () {
    $this->get('/hooks/github/shop')->assertStatus(405);
    $this->postJson('/hooks/bitbucket/shop', [])->assertStatus(404);
    githubPush(['padding' => str_repeat('x', 1024 * 1024)])->assertStatus(413);
});

it('is stateless: no session cookie, no CSRF token required', function () {
    $response = githubPush();
    $response->assertStatus(202);
    expect($response->headers->getCookies())->toBe([]);
});

it('rate-limits deliveries', function () {
    config(['cloudops.webhooks.per_minute' => 3]);
    foreach (range(1, 3) as $_) {
        githubPush(['ref' => 'refs/heads/other'])->assertStatus(202);
    }
    githubPush()->assertStatus(429);
});

it('stores the webhook secret encrypted', function () {
    $raw = (string) DB::table('applications')->where('slug', 'shop')->value('webhook_secret');
    expect($raw)->not->toContain(HOOK_SECRET)
        ->and(Application::query()->where('slug', 'shop')->value('webhook_secret'))->toBe(HOOK_SECRET)
        ->and(Application::query()->firstOrFail()->toArray())->not->toHaveKey('webhook_secret');
});
