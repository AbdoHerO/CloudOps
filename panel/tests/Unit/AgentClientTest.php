<?php

use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentProtocolError;
use App\Agent\Exceptions\AgentTimeout;
use App\Agent\Exceptions\AgentUnavailable;
use Tests\Support\Contracts;
use Tests\Support\FakeAgent;

it('sends one contract-valid request line and returns the result', function () {
    $fake = FakeAgent::ok(['ready' => true]);
    $result = (new AgentClient($fake->path))->call('system.prerequisites.read');

    expect($result)->toBe(['ready' => true]);
    $line = $fake->requestLine();
    expect($line)->toEndWith("\n");
    $request = json_decode($line, true);
    expect(Contracts::request(json_decode($line)))->toBeTrue()
        ->and($request['op'])->toBe('system.prerequisites.read')
        ->and(trim($line))->toContain('"params":{}');
});

it('raises the agent error code', function () {
    $fake = FakeAgent::error('unknown_operation', 'operation is not offered by this agent');
    try {
        (new AgentClient($fake->path))->call('shell.execute');
        $this->fail('no exception');
    } catch (AgentError $e) {
        expect($e->errorCode)->toBe('unknown_operation');
    }
});

it('reports an unreachable agent', function () {
    (new AgentClient('/nonexistent/agent.sock', 0.5))->call('system.prerequisites.read');
})->throws(AgentUnavailable::class);

it('rejects answers that are not valid responses', function (string $answer) {
    $fake = FakeAgent::start(fn (string $line): string => $answer);
    (new AgentClient($fake->path))->call('system.prerequisites.read');
})->with([
    'not json' => "garbage\n",
    'wrong version' => json_encode(['v' => 2, 'id' => '-', 'ok' => true, 'result' => []])."\n",
    'ok without result' => json_encode(['v' => 1, 'id' => '-', 'ok' => true])."\n",
    'error without code' => json_encode(['v' => 1, 'id' => '-', 'ok' => false, 'error' => ['message' => 'x']])."\n",
    'another request id' => json_encode(['v' => 1, 'id' => 'someone-else', 'ok' => true, 'result' => []])."\n",
])->throws(AgentProtocolError::class);

it('reports a closed connection without an answer', function () {
    $fake = FakeAgent::start(fn (string $line): ?string => null);
    (new AgentClient($fake->path))->call('system.prerequisites.read');
})->throws(AgentProtocolError::class);

it('times out when the agent does not answer', function () {
    $fake = FakeAgent::start(fn (string $line): string => "{}\n", 3.0);
    (new AgentClient($fake->path, 1.0, 1))->call('system.prerequisites.read');
})->throws(AgentTimeout::class);

it('refuses malformed operation names before connecting', function (string $op) {
    AgentClient::buildRequest($op);
})->with(['shell execute', 'exec', 'Exec.Run', '../etc', 'a.b.c.d.e', ''])->throws(InvalidArgumentException::class);

it('never puts parameters into exception messages', function () {
    $fake = FakeAgent::error('invalid_params', 'invalid at /params/content (maxLength)');
    try {
        (new AgentClient($fake->path))->call('app.env.write', ['slug' => 'shop', 'content' => 'APP_KEY=canary-secret-123']);
        $this->fail('no exception');
    } catch (AgentError $e) {
        expect($e->getMessage())->not->toContain('canary-secret-123');
    }
});
