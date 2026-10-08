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
        'laravel' => 'Laravel', 'php-error' => 'PHP errors', 'nginx-access' => 'Nginx access',
        'nginx-error' => 'Nginx errors', 'php-slow' => 'PHP slow requests', 'worker' => 'Queue workers',
    ];

    public function show(Request $request, Application $application, Agent $agent): View
    {
        $default = $application->type === 'laravel' ? 'laravel' : 'nginx-access';
        $source = (string) $request->query('source', $default);
        if (! array_key_exists($source, self::SOURCES)) {
            $source = $default;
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
            'sources' => $application->type === 'laravel' ? self::SOURCES : array_diff_key(self::SOURCES, ['laravel' => 1, 'worker' => 1]),
            'log' => $log, 'agentError' => $agentError,
        ]);
    }
}
