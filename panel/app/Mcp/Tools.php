<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\AuditEvent;
use App\Models\McpToken;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * The MCP tools. Almost every tool is one panel route (catalogue.php), run by RouteBridge as the
 * token's account, so it is exactly the panel's button. A few tools are the MCP's own: a guide,
 * who the token is, and waiting for a deployment or a job to finish.
 *
 * A read-only token sees and runs only the tools that change nothing. Tools reserved to platform
 * administrators are listed only for them (the route refuses anyone else anyway).
 */
final class Tools
{
    /** Longest wait a waiting tool accepts (an MCP call must answer well within 100 s through Cloudflare). */
    public const MAX_WAIT_SECONDS = 50;

    /** @var array<string, array{route: string, title: string, description: string, read: bool, destructive: bool, admin: bool, params: array<string, array<string, mixed>>, input: array<string, array<string, mixed>>, required: list<string>, files?: array<string, string>, query?: list<string>, body?: string}> */
    private array $catalogue;

    public function __construct(private readonly RouteBridge $bridge)
    {
        /** @var array<string, array{route: string, title: string, description: string, read: bool, destructive: bool, admin: bool, params: array<string, array<string, mixed>>, input: array<string, array<string, mixed>>, required: list<string>, files?: array<string, string>}> $catalogue */
        $catalogue = require __DIR__.'/catalogue.php';
        $this->catalogue = $catalogue;
    }

    /**
     * The route-backed tools, keyed by name (for tests and the documentation).
     *
     * @return array<string, array{route: string, title: string, description: string, read: bool, destructive: bool, admin: bool, params: array<string, array<string, mixed>>, input: array<string, array<string, mixed>>, required: list<string>, files?: array<string, string>}>
     */
    public function catalogue(): array
    {
        return $this->catalogue;
    }

    /**
     * The MCP's own tools (not panel routes).
     *
     * @return array<string, array{title: string, description: string, read: bool, destructive: bool, admin: bool, params: array<string, array<string, mixed>>, input: array<string, array<string, mixed>>, required: list<string>}>
     */
    public static function own(): array
    {
        return [
            'cloudops_guide' => [
                'title' => 'How to use CloudOps',
                'description' => 'Read this first: how CloudOps hosts websites (types, addresses, DNS, HTTPS, deployments, jobs) and the step-by-step way to deploy each kind of application through these tools. Changes nothing.',
                'read' => true, 'destructive' => false, 'admin' => false, 'params' => [], 'input' => [], 'required' => [],
            ],
            'cloudops_whoami' => [
                'title' => 'This token and account',
                'description' => 'Who this token acts as (account, platform administrator or not, hosting accounts and roles), its access (full or read only), the panel address, the server and how many tools it can use. Changes nothing.',
                'read' => true, 'destructive' => false, 'admin' => false, 'params' => [], 'input' => [], 'required' => [],
            ],
            'deployments_wait' => [
                'title' => 'Wait for a deployment',
                'description' => 'Waits until a deployment finishes (successful, failed or rolled back) or the wait ends, then returns its status, failed step and log, like deployments_show. Call it again if it is still running. Who may: any role in the website\'s account.',
                'read' => true, 'destructive' => false, 'admin' => false,
                'params' => ['deployment' => ['type' => 'integer', 'description' => 'The deployment id (from deployments_deploy\'s redirect /deployments/{id}, or deployments_list).']],
                'input' => ['seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_WAIT_SECONDS, 'description' => 'How long to wait at most (default 45).']],
                'required' => ['deployment'],
            ],
            'jobs_wait' => [
                'title' => 'Wait for a job',
                'description' => 'Waits until a hosting job (website creation from a ZIP, HTTPS for a domain, backups, restores, renewals...) finishes or the wait ends, then returns its status, stage, progress and error, like jobs_status. Call it again if it is still running.',
                'read' => true, 'destructive' => false, 'admin' => false,
                'params' => ['job' => ['type' => 'integer', 'description' => 'The job id (from the redirect /jobs/{id} of the tool that started it, or jobs_list).']],
                'input' => ['seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_WAIT_SECONDS, 'description' => 'How long to wait at most (default 45).']],
                'required' => ['job'],
            ],
        ];
    }

    public function exists(string $name): bool
    {
        return isset($this->catalogue[$name]) || isset(self::own()[$name]);
    }

    public function count(bool $readOnly = false): int
    {
        $all = $this->catalogue + self::own();

        return count($readOnly ? array_filter($all, fn (array $t): bool => $t['read']) : $all);
    }

    /**
     * The tools/list answer for this token.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(McpToken $token): array
    {
        $out = [];
        foreach ($this->catalogue + self::own() as $name => $tool) {
            if ($this->hidden($tool, $token)) {
                continue;
            }
            $properties = $tool['params'] + $tool['input'];
            $out[] = [
                'name' => $name,
                'title' => $tool['title'],
                'description' => $tool['description'],
                'inputSchema' => ['type' => 'object', 'properties' => $properties === [] ? new \stdClass : $properties,
                    'required' => $tool['required'], 'additionalProperties' => false],
                'annotations' => ['title' => $tool['title'], 'readOnlyHint' => $tool['read'], 'destructiveHint' => $tool['destructive'],
                    'idempotentHint' => $tool['read'], 'openWorldHint' => false],
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function call(string $name, array $arguments, McpToken $token): Result
    {
        $tool = $this->catalogue[$name] ?? self::own()[$name] ?? null;
        if ($tool === null) {
            return Result::failure(404, "Unknown tool: {$name}.");
        }
        if ($token->readOnly() && ! $tool['read']) {
            $result = Result::failure(403, 'This token is read only: it cannot run tools that change something.');
        } elseif ($tool['admin'] && ! $token->user->is_admin) {
            $result = Result::failure(403, 'Only a platform administrator may do that.');
        } elseif (($invalid = $this->check($tool, $arguments)) !== null) {
            $result = $invalid;
        } else {
            $result = match ($name) {
                'cloudops_guide' => Result::success(null, ['guide' => Handoff::guide()]),
                'cloudops_whoami' => $this->whoami($token),
                'deployments_wait' => $this->wait($token->user, 'deployments.show', ['deployment' => (int) $arguments['deployment']], $arguments,
                    fn (Result $r): bool => ($r->data['view']['running'] ?? false) !== true),
                'jobs_wait' => $this->wait($token->user, 'jobs.status', ['job' => (int) $arguments['job']], $arguments,
                    fn (Result $r): bool => ($r->data['json']['finished'] ?? true) === true),
                default => $this->route($name, $arguments, $token->user),
            };
        }
        AuditEvent::record('mcp:'.$token->id.':user:'.$token->user_id, 'mcp.'.mb_substr($name, 0, 60), $result->ok ? 'ok' : 'refused_'.$result->status);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $tool
     */
    private function hidden(array $tool, McpToken $token): bool
    {
        return ($token->readOnly() && ! $tool['read']) || ($tool['admin'] && ! $token->user->is_admin);
    }

    /**
     * Arguments that cannot be sent as they are: unknown names, missing required ones, files that are not base64.
     *
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function check(array $tool, array $arguments): ?Result
    {
        $errors = [];
        foreach (array_keys(array_diff_key($arguments, $tool['params'] + $tool['input'])) as $unknown) {
            $errors[(string) $unknown][] = 'Unknown argument for this tool.';
        }
        // Present is enough: whether an empty value is acceptable is the panel's own validation.
        foreach ($tool['required'] as $key) {
            if (! array_key_exists($key, $arguments) || $arguments[$key] === null) {
                $errors[$key][] = 'Required.';
            }
        }
        foreach (array_keys($tool['params']) as $key) {
            if (array_key_exists($key, $arguments) && ((! is_string($arguments[$key]) && ! is_int($arguments[$key])) || $arguments[$key] === '')) {
                $errors[$key][] = 'A text or a number is expected.';
            }
        }
        foreach (array_keys($tool['files'] ?? []) as $key) {
            $value = $arguments[$key] ?? null;
            if ($value === null) {
                continue;
            }
            $list = is_array($value) && array_is_list($value) ? $value : [$value];
            foreach ($list as $file) {
                if (! is_array($file) || ! is_string($file['name'] ?? null) || ! is_string($file['content_base64'] ?? null)
                    || base64_decode($file['content_base64'], true) === false) {
                    $errors[$key][] = 'A file is {"name": "...", "content_base64": "<base64 of the bytes>"} (or a list of them where the tool takes several).';
                    break;
                }
            }
        }
        if (isset($tool['body']) && is_string($arguments[$tool['body']] ?? null) && base64_decode($arguments[$tool['body']], true) === false) {
            $errors[$tool['body']][] = 'Base64 is expected.';
        }

        return $errors === [] ? null : Result::failure(422, 'The arguments were refused before reaching the panel.', $errors);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function route(string $name, array $arguments, User $user): Result
    {
        $tool = $this->catalogue[$name];
        $parameters = [];
        foreach (array_keys($tool['params']) as $key) {
            if (array_key_exists($key, $arguments)) {
                $parameters[$key] = (string) $arguments[$key];
            }
        }
        $input = array_diff_key($arguments, $tool['params']);
        // Inputs the panel reads from the query string (an upload chunk's offset) go there.
        foreach ($tool['query'] ?? [] as $key) {
            if (array_key_exists($key, $input)) {
                $parameters[$key] = (string) (is_bool($input[$key]) ? (int) $input[$key] : $input[$key]);
                unset($input[$key]);
            }
        }
        // An input the panel reads as the raw request body (an upload chunk) is sent as the body.
        $content = null;
        if (isset($tool['body']) && array_key_exists($tool['body'], $input)) {
            $content = (string) base64_decode((string) $input[$tool['body']], true);
            unset($input[$tool['body']]);
        }
        $files = [];
        $temporary = [];
        try {
            foreach (array_keys($tool['files'] ?? []) as $key) {
                if (! isset($input[$key])) {
                    continue;
                }
                $value = $input[$key];
                $several = is_array($value) && array_is_list($value);
                $uploaded = [];
                foreach ($several ? $value : [$value] as $file) {
                    $path = (string) tempnam(sys_get_temp_dir(), 'cloudops-mcp-');
                    $temporary[] = $path;
                    file_put_contents($path, (string) base64_decode((string) $file['content_base64'], true));
                    $uploaded[] = new UploadedFile($path, basename((string) $file['name']), null, UPLOAD_ERR_OK, true);
                }
                $files[$key] = $several ? $uploaded : $uploaded[0];
                unset($input[$key]);
            }

            return $this->bridge->call($user, $tool['route'], $parameters, $input, $files, $content);
        } finally {
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * Repeat a read route until it says the work is done or the wait ends.
     *
     * @param  array<string, int>  $parameters
     * @param  array<string, mixed>  $arguments
     * @param  callable(Result): bool  $done
     */
    private function wait(User $user, string $route, array $parameters, array $arguments, callable $done): Result
    {
        $seconds = max(1, min(self::MAX_WAIT_SECONDS, (int) ($arguments['seconds'] ?? 45)));
        $until = microtime(true) + $seconds;
        do {
            $result = $this->bridge->call($user, $route, $parameters, []);
            if (! $result->ok || $done($result)) {
                return $result;
            }
            usleep(2_000_000);
        } while (microtime(true) < $until);

        return new Result(true, $result->status, 'Still running: call this tool again to keep waiting.', [], $result->data);
    }

    private function whoami(McpToken $token): Result
    {
        $user = $token->user;
        $accounts = $user->accounts()->get()->map(fn ($a): array => ['id' => $a->id, 'name' => $a->name, 'role' => $a->membership->role])->all();

        return Result::success(null, [
            'token' => ['name' => $token->name, 'access' => McpToken::SCOPES[$token->scope] ?? $token->scope,
                'expires_at' => $token->expires_at?->toIso8601String()],
            'account' => ['name' => $user->name, 'email' => $user->email, 'platform_administrator' => (bool) $user->is_admin, 'hosting_accounts' => $accounts],
            'panel' => Handoff::endpoint(),
            'server' => ['name' => (string) config('cloudops.server.name'), 'public_ip' => (string) config('cloudops.server.public_ip')],
            'tools' => $this->count($token->readOnly()),
        ]);
    }
}
