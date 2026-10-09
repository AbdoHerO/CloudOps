<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Agent\Agent;
use RuntimeException;
use Throwable;

/**
 * Plays the agent for the File Manager: answers from a script, records every call, reads what
 * the panel put in the transfer folder (write, upload) and creates downloads there.
 */
final class FileAgent extends Agent
{
    /** @var list<array{op: string, params: array<string, mixed>, transfer?: string}> */
    public array $calls = [];

    /** @var array<string, list<array<string, mixed>|Throwable>> */
    public array $answers = [];

    public function __construct(private readonly string $dir) {}

    /**
     * @param  array<string, mixed>|Throwable  $a
     */
    public function answer(string $op, array|Throwable $a): self
    {
        $this->answers[$op][] = $a;

        return $this;
    }

    protected function run(string $operation, array $params = []): array
    {
        $call = ['op' => $operation, 'params' => $params];
        $file = isset($params['transfer']) ? $this->dir.'/'.$params['transfer'] : null;
        if ($file !== null && in_array($operation, ['filesystem.write', 'filesystem.upload'], true)) {
            $call['transfer'] = (string) file_get_contents($file);
        }
        $this->calls[] = $call;
        $next = array_shift($this->answers[$operation]) ?? throw new RuntimeException("no scripted answer for {$operation}");
        if ($next instanceof Throwable) {
            throw $next;
        }
        if ($operation === 'filesystem.download' && $file !== null) {
            file_put_contents($file, 'downloaded bytes');
        }

        return $next;
    }
}
