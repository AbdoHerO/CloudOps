<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Auth\AccessJwt;
use App\Auth\RecoveryCodes;
use App\Auth\Totp;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\Invitation;
use App\Models\Server;
use App\Models\User;
use App\Monitoring\Monitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

const TEAM = 'cloudops-test.cloudflareaccess.com';
const AUD = 'aud-tag-0123456789';

/**
 * @return array{0: OpenSSLAsymmetricKey, 1: string} the private key and its self-signed certificate
 */
function accessKey(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => TEAM], $key, ['digest_alg' => 'sha256']);
    $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
    openssl_x509_export($cert, $pem);

    return [$key, $pem];
}

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/**
 * @param  array<string, mixed>  $claims
 */
function accessToken(OpenSSLAsymmetricKey $key, array $claims, string $kid = 'kid-1', string $alg = 'RS256'): string
{
    $h = b64url((string) json_encode(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT']));
    $p = b64url((string) json_encode($claims + ['aud' => [AUD], 'iss' => 'https://'.TEAM, 'exp' => time() + 300, 'nbf' => time() - 5]));
    openssl_sign("{$h}.{$p}", $sig, $key, OPENSSL_ALGO_SHA256);

    return "{$h}.{$p}.".b64url($sig);
}

beforeEach(function () {
    [$this->key, $cert] = accessKey();
    Http::fake(['https://'.TEAM.'/cdn-cgi/access/certs' => Http::response(['keys' => [], 'public_certs' => [['kid' => 'kid-1', 'cert' => $cert]]])]);
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
});

it('verifies Cloudflare Access tokens', function () {
    $jwt = app(AccessJwt::class);
    [$otherKey] = accessKey();

    expect($jwt->valid(accessToken($this->key, []), TEAM, AUD))->toBeTrue()
        ->and($jwt->valid(accessToken($otherKey, []), TEAM, AUD))->toBeFalse()                       // not signed by the team
        ->and($jwt->valid(accessToken($this->key, ['aud' => ['another-app']]), TEAM, AUD))->toBeFalse()
        ->and($jwt->valid(accessToken($this->key, ['iss' => 'https://evil.cloudflareaccess.com']), TEAM, AUD))->toBeFalse()
        ->and($jwt->valid(accessToken($this->key, ['exp' => time() - 120]), TEAM, AUD))->toBeFalse()
        ->and($jwt->valid(accessToken($this->key, [], 'unknown-kid'), TEAM, AUD))->toBeFalse()
        ->and($jwt->valid(accessToken($this->key, [], 'kid-1', 'none'), TEAM, AUD))->toBeFalse()
        ->and($jwt->valid('not.a-jwt', TEAM, AUD))->toBeFalse()
        ->and($jwt->valid(accessToken($this->key, ['type' => 'meta']), TEAM, AUD))->toBeFalse()   // the login redirect's token
        ->and($jwt->valid(accessToken($this->key, ['type' => 'app']), TEAM, AUD))->toBeTrue();
});

it('requires Access on every panel page once configured, except the loopback site and webhooks', function () {
    config(['cloudops.access.team_domain' => TEAM, 'cloudops.access.aud' => AUD]);

    $this->get('/login')->assertStatus(403);
    $this->withHeader('Cf-Access-Jwt-Assertion', 'forged.token.value')->get('/login')->assertStatus(403);
    $this->withHeader('Cf-Access-Jwt-Assertion', accessToken($this->key, []))->get('/login')->assertOk();
    $this->withServerVariables(['CLOUDOPS_LOOPBACK' => '1'])->get('/login')->assertOk();
    $this->postJson('/hooks/github/nosuchapp', [])->assertStatus(403)->assertJson(['message' => 'invalid signature']); // not Access's 403
    $this->get('/up')->assertOk();
});

it('does not check Access before it is configured', function () {
    $this->get('/login')->assertOk();
});

it('refuses every request to the public site while Access is not configured', function () {
    $public = ['CLOUDOPS_PUBLIC' => '1'];
    $this->withServerVariables($public)->get('/login')->assertStatus(403)->assertSee('Cloudflare Access is not configured');
    $this->withServerVariables($public)->get('/setup')->assertStatus(403);
    $this->withServerVariables($public)->get('/')->assertStatus(403);
});

/**
 * Configure Access with the two owner addresses and send requests as if through Access.
 */
function throughAccess(object $test, string $email): void
{
    config(['cloudops.access.team_domain' => TEAM, 'cloudops.access.aud' => AUD,
        'cloudops.access.owner_emails' => ['owner@example.com', 'second@example.com']]);
    $test->withServerVariables(['CLOUDOPS_PUBLIC' => '1'])
        ->withHeader('Cf-Access-Jwt-Assertion', accessToken($test->key, ['email' => $email]));
}

it('creates the owner account in the browser once, for an owner address Access verified', function () {
    throughAccess($this, 'Owner@Example.com');

    $this->get('/login')->assertRedirect('/setup');
    $this->get('/setup')->assertOk()->assertSee('owner@example.com')->assertSee('At least 16 characters');
    $this->post('/setup', ['name' => 'Abdo', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
    $this->post('/setup', ['name' => 'Abdo', 'password' => 'correct horse battery staple', 'password_confirmation' => 'correct horse battery staple'])
        ->assertRedirect('/setup/two-factor');

    $page = $this->get('/setup/two-factor')->assertOk()->assertSee('<svg', false)->assertSee('Scan this code');
    $secret = Crypt::decryptString(session('setup.pending')['secret']);
    expect($page->getContent())->not->toContain('<?xml');
    $this->post('/setup/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
    expect(User::query()->exists())->toBeFalse();
    $this->post('/setup/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/setup/done');

    $user = User::query()->sole();
    expect($user->email)->toBe('owner@example.com')
        ->and($user->hasTwoFactor())->toBeTrue()
        ->and($user->two_factor_secret)->toBe($secret)
        ->and($user->name)->toBe('Abdo')
        ->and(AuditEvent::query()->where('operation', 'panel.owner.setup')->where('outcome', 'ok')->exists())->toBeTrue();
    $this->assertAuthenticatedAs($user);

    $done = $this->get('/setup/done')->assertOk()->assertSee('recovery codes');
    preg_match('#<pre[^>]*>(.*?)</pre>#s', (string) $done->getContent(), $pre);
    expect(preg_match_all('/^[a-z2-7]{5}-[a-z2-7]{5}$/m', $pre[1] ?? ''))->toBe(RecoveryCodes::COUNT);
    $this->get('/setup/done')->assertRedirect('/'); // shown once
    $this->post('/logout');
    $this->get('/setup')->assertNotFound(); // gone for good
    $this->get('/login')->assertOk()->assertSee('Sign in');
});

it('never offers the setup to another address, without Access, on the loopback site, or once an account exists', function () {
    throughAccess($this, 'stranger@example.com');
    $this->get('/setup')->assertNotFound();
    $this->get('/login')->assertOk();

    $this->flushHeaders();
    $this->withServerVariables(['CLOUDOPS_LOOPBACK' => '1'])->get('/setup')->assertNotFound();

    throughAccess($this, 'second@example.com');
    $this->get('/setup')->assertOk();
    User::factory()->create();
    $this->get('/setup')->assertNotFound();
    $this->post('/setup', ['name' => 'x', 'password' => str_repeat('p', 20), 'password_confirmation' => str_repeat('p', 20)])->assertNotFound();
});

it('makes the session cookie Secure over HTTPS', function () {
    throughAccess($this, 'stranger@example.com');
    $cookies = $this->get('https://panel.example.com/login')->assertOk()->headers->getCookies();
    $session = collect($cookies)->first(fn ($c) => $c->getName() === config('session.cookie'));
    expect($session)->not->toBeNull()
        ->and($session->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe('strict');
});

it('issues a certificate for one of the application hostnames', function () {
    $this->actingAs(User::factory()->create());
    $shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
    $this->agent->answer('cert.issue', ['hostname' => 'shop.example.com', 'method' => 'origin_ca', 'not_after' => '2041-10-08T00:00:00Z'])
        ->answer('cert.issue', new AgentError('precondition_failed', 'no Cloudflare token'));

    $this->from('/applications/shop')->post('/applications/shop/certificates', ['hostname' => 'other.example.com'])->assertSessionHasErrors('certificate');
    expect(HostingJob::query()->count())->toBe(0);
    $this->post('/applications/shop/certificates', ['hostname' => 'shop.example.com'])->assertRedirect();
    $this->post('/applications/shop/certificates', ['hostname' => 'shop.example.com'])->assertRedirect();

    [$ok, $failed] = HostingJob::query()->orderBy('id')->get()->all();
    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop', 'hostname' => 'shop.example.com', 'method' => 'origin_ca'])
        ->and($ok->status)->toBe('successful')->and($ok->application_id)->toBe($shop->id)
        ->and($ok->stage)->toBe('shop.example.com is served over HTTPS (certificate valid until 2041-10-08).')
        ->and($failed->status)->toBe('failed')->and($failed->error)->toBe('HTTPS could not be enabled for shop.example.com. It cannot be done in the current state.');
});

it('checks an HTTPS hostname through its HTTPS server', function () {
    $shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed', 'health_path' => '/up',
    ]);
    $shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
    Http::fake([
        'http://127.0.0.1/up' => Http::response('', 301, ['Location' => 'https://shop.example.com/up']),
        'https://shop.example.com/up' => Http::response('ok', 200),
    ]);
    $this->agent->answer('worker.status', ['workers' => [], 'scheduler' => false]);

    expect(app(Monitor::class)->check($shop)->healthy)->toBeTrue();
});

it('accepts an invitation on the public panel only from the address Access verified as the invited one', function () {
    User::factory()->create(['email' => 'owner@example.com']);
    $token = Invitation::newToken();
    Invitation::query()->create(['email' => 'sara@example.com', 'hosting_account_id' => HostingAccount::main()->id, 'role' => 'viewer',
        'token_hash' => Invitation::hash($token), 'expires_at' => now()->addDay()]);
    $form = ['code' => $token, 'name' => 'Sara', 'password' => 'correct horse battery staple', 'password_confirmation' => 'correct horse battery staple'];

    throughAccess($this, 'stranger@example.com'); // holds the link, but is not the invited address
    $this->post('/invitations/accept', $form)->assertSessionHasErrors('code');
    expect(session()->has('invitation.pending'))->toBeFalse()
        ->and(AuditEvent::query()->where('operation', 'panel.invitation.accept')->where('outcome', 'wrong_address')->exists())->toBeTrue();

    throughAccess($this, 'sara@example.com');
    $this->post('/invitations/accept', $form)->assertRedirect('/invitations/two-factor');
});
