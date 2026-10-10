<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The logs of one application. The agent reads only that application's fixed log sources and
 * masks every secret value of its .env.
 */
final class LogController
{
    public const SOURCES = [
        'runtime' => 'Node.js', 'laravel' => 'Laravel', 'php-error' => 'PHP errors', 'nginx-access' => 'Nginx access',
        'nginx-error' => 'Nginx errors', 'php-slow' => 'PHP slow requests', 'worker' => 'Queue workers',
    ];

    /** The log sources each website type has; the first one opens by default. */
    public const BY_TYPE = [
        'laravel' => ['laravel', 'php-error', 'nginx-access', 'nginx-error', 'php-slow', 'worker'],
        'php' => ['nginx-access', 'php-error', 'nginx-error', 'php-slow'],
        'static' => ['nginx-access', 'nginx-error'],
        'nextjs' => ['runtime', 'nginx-access', 'nginx-error'],
        'node' => ['runtime', 'nginx-access', 'nginx-error'],
    ];

    public function show(Request $request, Application $application, Agent $agent): View
    {
        $sources = [];
        foreach (self::BY_TYPE[$application->type] ?? self::BY_TYPE['php'] as $key) {
            $sources[$key] = self::SOURCES[$key];
        }
        $source = (string) $request->query('source', (string) array_key_first($sources));
        if (! array_key_exists($source, $sources)) {
            $source = (string) array_key_first($sources);
        }
        $log = null;
        $agentError = null;
        try {
            $log = $agent->readLog($application->slug, $source, 300);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.logs', [
            'application' => $application, 'tab' => 'logs', 'source' => $source,
            'sources' => $sources,
            'log' => $log, 'agentError' => $agentError,
        ]);
    }
}
