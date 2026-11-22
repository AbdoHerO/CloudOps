<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentUnavailable;
use App\Mcp\Handoff;
use App\Mcp\Server as McpServer;
use App\Mcp\Tools;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\McpToken;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\RecordingAgent;

/*
 * The MCP endpoint (Settings → MCP access): Bearer tokens, the protocol, and tools that are the
 * panel's own routes with the panel's own permission checks.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->admin = User::factory()->create(['email' => 'admin@example.com', 'is_admin' => true]);
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'hosting_account_id' => HostingAccount::main()->id,
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $this->shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
});

function mcpTokenFor(User $user, string $scope = McpToken::FULL, array $over = []): string
{
    $plain = McpToken::newToken();
    McpToken::query()->create(['user_id' => $user->id, 'name' => 'test', 'token_hash' => McpToken::hash($plain),
        'prefix' => substr($plain, 0, 12), 'scope' => $scope])->forceFill($over)->save();

    return $plain;
}

/** The tool that runs a panel route. */
function mcpTool(string $route): string
{
    foreach (app(Tools::class)->catalogue() as $name => $tool) {
        if ($tool['route'] === $route) {
            return $name;
        }
    }
    throw new RuntimeException("no tool for {$route}");
}

function mcpPost(object $test, ?string $token, array $message, array $headers = []): TestResponse
{
    return $test->withHeaders(($token !== null ? ['Authorization' => 'Bearer '.$token] : []) + $headers)->postJson('/mcp', $message);
}

function mcpCall(object $test, string $token, string $tool, array $arguments = []): array
{
    return mcpPost($test, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])
        ->assertOk()->json('result');
}

it('refuses a request without a valid token', function () {
    $revoked = mcpTokenFor($this->admin, over: ['revoked_at' => now()]);
    $expired = mcpTokenFor($this->admin, over: ['expires_at' => now()->subMinute()]);
    $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

    mcpPost($this, null, $ping)->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer realm="CloudOps MCP"');
    mcpPost($this, 'cop_mcp_not-a-real-token', $ping)->assertStatus(401);
    mcpPost($this, $revoked, $ping)->assertStatus(401);
    mcpPost($this, $expired, $ping)->assertStatus(401);
    expect(AuditEvent::query()->where('operation', 'mcp.request')->where('outcome', 'invalid_token')->count())->toBe(4);
});

it('speaks the MCP protocol over plain JSON', function () {
    $token = mcpTokenFor($this->admin);
    $this->get('/mcp')->assertStatus(405);

    $init = mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 't', 'version' => '1']]])->assertOk();
    expect($init->json('result.protocolVersion'))->toBe('2025-06-18')
        ->and($init->json('result.serverInfo.name'))->toBe('cloudops')
        ->and($init->json('result.capabilities.tools'))->not->toBeNull()
        ->and($init->json('result.instructions'))->toContain('cloudops_guide');
    expect(mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']])
        ->json('result.protocolVersion'))->toBe(McpServer::VERSIONS[0]);

    mcpPost($this, $token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
    mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'])->assertOk()->assertJsonPath('id', 3);
    expect(mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/subscribe'])->json('error.code'))->toBe(-32601);
    $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/mcp', [['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping']])->assertStatus(400);
});

it('refuses a web page from another site', function () {
    $token = mcpTokenFor($this->admin);
    mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.example'])->assertStatus(403);
    // The panel's own address is fine (requests in tests go to APP_URL).
    $own = parse_url((string) config('app.url'), PHP_URL_SCHEME).'://'.parse_url((string) config('app.url'), PHP_URL_HOST);
    mcpPost($this, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => $own])->assertOk();
});

it('lists every tool for an administrator, only the reading ones for a read-only token', function () {
    $full = mcpPost($this, mcpTokenFor($this->admin), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools');
    $read = mcpPost($this, mcpTokenFor($this->admin, McpToken::READ), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools');

    expect(count($full))->toBe(app(Tools::class)->count())
        ->and(count($read))->toBe(app(Tools::class)->count(readOnly: true))
        ->and(collect($read)->every(fn (array $t): bool => $t['annotations']['readOnlyHint'] === true))->toBeTrue()
        ->and(collect($full)->firstWhere('name', mcpTool('environment.set'))['inputSchema']['required'])->toContain('application', 'key');
});

it('hides the tools reserved to administrators from other accounts', function () {
    $dev = User::factory()->create(['is_admin' => false]);
    HostingAccount::main()->users()->attach($dev->id, ['role' => 'developer']);
    $names = collect(mcpPost($this, mcpTokenFor($dev), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name');

    $adminOnly = collect(app(Tools::class)->catalogue())->filter(fn (array $t): bool => $t['admin'])->keys();
    expect($adminOnly)->not->toBeEmpty()
        ->and($names->intersect($adminOnly)->all())->toBe([]);
    $result = mcpCall($this, mcpTokenFor($dev), $adminOnly->first());
    expect($result['isError'])->toBeTrue()->and($result['structuredContent']['status'])->toBe(403);
});

it('reads a panel page through its route, as the token account', function () {
    $result = mcpCall($this, mcpTokenFor($this->admin), mcpTool('applications.index'));

    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['data']['page'])->toBe('applications.index')
        ->and(collect($result['structuredContent']['data']['view']['applications'])->pluck('slug')->all())->toBe(['shop'])
        ->and(json_decode($result['content'][0]['text'], true)['ok'])->toBeTrue();
    // Models keep their hidden fields hidden.
    expect(json_encode($result))->not->toContain('webhook_secret')->not->toContain('password');
});

it('keeps the account boundary: a website of another account does not exist for the token', function () {
    $other = HostingAccount::query()->create(['name' => 'Client Co']);
    $viewer = User::factory()->create(['is_admin' => false]);
    $other->users()->attach($viewer->id, ['role' => 'viewer']);
    $token = mcpTokenFor($viewer);

    $result = mcpCall($this, $token, mcpTool('applications.show'), ['application' => 'shop']);
    expect($result['isError'])->toBeTrue()->and($result['structuredContent']['status'])->toBe(404);
    $list = mcpCall($this, $token, mcpTool('applications.index'));
    expect($list['structuredContent']['data']['view']['applications'])->toBe([]);
});

it('runs an action with the panel validation, and refuses it with a read-only token', function () {
    $this->agent->answer('app.env.read', ['exists' => true, 'content' => "APP_KEY=***\n", 'masked_keys' => ['APP_KEY']])
        ->answer('app.env.write', ['bytes' => 10, 'refreshed' => true]);
    $tool = mcpTool('environment.set');

    $readOnly = mcpCall($this, mcpTokenFor($this->admin, McpToken::READ), $tool, ['application' => 'shop', 'key' => 'MAIL_HOST', 'value' => 'smtp']);
    expect($readOnly['isError'])->toBeTrue()->and($readOnly['structuredContent']['status'])->toBe(403);

    $token = mcpTokenFor($this->admin);
    $invalid = mcpCall($this, $token, $tool, ['application' => 'shop', 'key' => 'lower case', 'value' => 'x']);
    expect($invalid['isError'])->toBeTrue()->and($invalid['structuredContent']['status'])->toBe(422)
        ->and($invalid['structuredContent']['errors'])->toHaveKey('key');

    $unknown = mcpCall($this, $token, $tool, ['application' => 'shop', 'key' => 'MAIL_HOST', 'nope' => 1]);
    expect($unknown['structuredContent']['errors'])->toHaveKey('nope');

    $done = mcpCall($this, $token, $tool, ['application' => 'shop', 'key' => 'MAIL_HOST', 'value' => 'smtp.example.com']);
    expect($done['isError'])->toBeFalse()
        ->and($done['structuredContent']['status'])->toBe(302)
        ->and($done['structuredContent']['redirect'])->toContain('/applications/shop/environment')
        ->and($done['structuredContent']['message'])->not->toBeEmpty()
        ->and(collect($this->agent->calls)->pluck('op')->all())->toContain('app.env.write');
    expect(AuditEvent::query()->where('operation', 'mcp.'.$tool)->where('outcome', 'ok')->value('actor'))->toStartWith('mcp:');
    $model = McpToken::query()->where('scope', McpToken::FULL)->latest('id')->first();
    expect($model->calls)->toBe(3)->and($model->last_used_at)->not->toBeNull();
});

it('answers the guide, who the token is, and waits for a finished job', function () {
    $token = mcpTokenFor($this->admin);
    expect(mcpCall($this, $token, 'cloudops_guide')['structuredContent']['data']['guide'])->toContain('Deploy an application from Git');
    $who = mcpCall($this, $token, 'cloudops_whoami')['structuredContent']['data'];
    expect($who['account']['email'])->toBe('admin@example.com')->and($who['account']['platform_administrator'])->toBeTrue()
        ->and($who['token']['access'])->toBe('Full access');

    $job = HostingJob::query()->create(['application_id' => $this->shop->id, 'type' => 'backup.create', 'status' => 'successful', 'resource' => 'shop',
        'requested_by' => 'user:'.$this->admin->id, 'finished_at' => now()]);
    $wait = mcpCall($this, $token, 'jobs_wait', ['job' => $job->id, 'seconds' => 1]);
    expect($wait['isError'])->toBeFalse()->and($wait['structuredContent']['data']['json']['finished'])->toBeTrue();
});

it('makes, shows once and revokes tokens in Settings, for administrators only', function () {
    $dev = User::factory()->create(['is_admin' => false]);
    $this->actingAs($dev)->get('/settings/mcp')->assertForbidden();

    $this->actingAs($this->admin)->get('/settings/mcp')->assertOk()->assertSee('MCP access')->assertSee('/mcp');
    $page = $this->post('/settings/mcp', ['name' => 'Claude Code', 'scope' => 'full', 'days' => 30])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    preg_match('/cop_mcp_[A-Za-z0-9_-]{43}/', (string) $page->getContent(), $m);
    $plain = $m[0] ?? '';
    $model = McpToken::query()->sole();
    expect($plain)->not->toBe('')
        ->and($model->token_hash)->toBe(McpToken::hash($plain))
        ->and($model->expires_at->isFuture())->toBeTrue()
        ->and($page->getContent())->toContain('claude mcp add --transport http cloudops')
        ->and(McpToken::query()->where('token_hash', $plain)->exists())->toBeFalse();

    mcpPost($this, $plain, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();
    $this->actingAs($this->admin)->delete('/settings/mcp/'.$model->id)->assertRedirect('/settings/mcp');
    mcpPost($this, $plain, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
});

it('sends agents to the dedicated MCP hostname, where the token alone is enough', function () {
    // A panel behind Cloudflare Access (the team alone: these test requests need no Access token).
    config(['cloudops.access.team_domain' => 'team.cloudflareaccess.com']);
    expect(Handoff::endpoint())->toBe(rtrim((string) config('app.url'), '/').'/mcp')
        ->and(Handoff::behindAccess())->toBeTrue()
        ->and(Handoff::prompt('cop_mcp_x', McpToken::FULL))->toContain('CF-Access-Client-Id');

    config(['cloudops.mcp.hostname' => 'mcp.example.com']);
    $prompt = Handoff::prompt('cop_mcp_x', McpToken::FULL);
    expect(Handoff::endpoint())->toBe('https://mcp.example.com/mcp')
        ->and(Handoff::behindAccess())->toBeFalse()
        ->and($prompt)->toContain('- URL: https://mcp.example.com/mcp')
        ->and($prompt)->toContain('claude mcp add --transport http cloudops https://mcp.example.com/mcp')
        ->and($prompt)->not->toContain('CF-Access-Client-Id')
        ->and($prompt)->not->toContain('Cloudflare Access');
    $this->actingAs($this->admin)->get('/settings/mcp')->assertOk()
        ->assertSee('https://mcp.example.com/mcp')->assertDontSee('cannot sign in to Cloudflare Access');

    // The endpoint answers on that host, and that host is its own origin.
    $token = mcpTokenFor($this->admin);
    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Origin' => 'https://mcp.example.com'])
        ->postJson('https://mcp.example.com/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();
    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Origin' => 'https://evil.example'])
        ->postJson('https://mcp.example.com/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(403);
});

it('answers every reading tool without failing, even while the agent is unreachable', function () {
    // The agent is down: every page must still answer (with its agentError), never a crash.
    $transfer = sys_get_temp_dir().'/cloudops-mcp-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $transfer]);
    app()->instance(Agent::class, new class extends Agent
    {
        public function __construct() {}

        protected function run(string $operation, array $params = []): array
        {
            throw new AgentUnavailable('the agent is not running (test)');
        }
    });
    $deployment = $this->shop->deployments()->create(['status' => 'successful', 'trigger' => 'manual', 'ref' => 'main', 'requested_by' => 'user:1']);
    $job = HostingJob::query()->create(['application_id' => $this->shop->id, 'type' => 'backup.create', 'status' => 'running', 'resource' => 'shop', 'requested_by' => 'user:'.$this->admin->id]);
    Domain::query()->create(['hosting_account_id' => HostingAccount::main()->id, 'name' => 'example.com', 'status' => 'active']);
    $arguments = ['application' => 'shop', 'deployment' => $deployment->id, 'job' => $job->id, 'domain' => 'example.com',
        'upload' => str_repeat('a', 32), 'area' => 'source', 'path' => 'index.php'];
    $token = mcpTokenFor($this->admin, McpToken::READ);

    foreach (app(Tools::class)->catalogue() as $name => $tool) {
        if (! $tool['read']) {
            continue;
        }
        $args = array_intersect_key($arguments, $tool['params'] + array_flip($tool['required']));
        $result = mcpCall($this, $token, $name, $args)['structuredContent'];
        expect($result['status'])->not->toBe(500, "{$name}: ".($result['message'] ?? ''));
    }
    foreach (glob($transfer.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($transfer);
});
