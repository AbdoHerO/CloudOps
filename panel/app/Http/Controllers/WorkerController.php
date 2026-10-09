<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Queue workers (systemd units) and the Laravel scheduler (cron) of an application. Both run as
 * the application user; the agent writes and controls only its own units, by exact name.
 */
final class WorkerController
{
    public function show(Application $application, Agent $agent): View
    {
        $workers = null;
        $record = null;
        $agentError = null;
        try {
            $workers = $agent->workerStatus($application->slug);
            $record = $agent->application($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.workers', [
            'application' => $application, 'tab' => 'workers', 'workers' => $workers,
            'queues' => is_array($record['workers']['queues'] ?? null) ? $record['workers']['queues'] : [],
            'agentError' => $agentError,
        ]);
    }

    public function apply(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{count: string, queues?: ?string} $data */
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:0', 'max:4'],
            'queues' => ['nullable', 'string', 'max:200'],
        ]);
        $queues = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['queues'] ?? '')) ?: [])));

        return $this->attempt($application, 'workers.apply', function () use ($agent, $application, $data, $queues): string {
            $r = $agent->applyWorkers($application->slug, (int) $data['count'], $queues);

            return $r['count'] === 0 ? 'Queue workers stopped and removed.' : "{$r['active']} of {$r['count']} queue worker(s) running.";
        });
    }

    public function restart(Application $application, Agent $agent): RedirectResponse
    {
        return $this->attempt($application, 'workers.restart', fn (): string => $agent->restartWorkers($application->slug).' worker(s) restarting (each finishes its current job first).');
    }

    public function scheduler(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $enabled = $request->boolean('enabled');

        return $this->attempt($application, 'workers.scheduler', fn (): string => $agent->applyScheduler($application->slug, $enabled)
            ? 'Scheduler on: schedule:run every minute as the application user.' : 'Scheduler off.');
    }

    /**
     * @param  callable(): string  $call
     */
    private function attempt(Application $application, string $action, callable $call): RedirectResponse
    {
        try {
            $message = $call();
        } catch (AgentError $e) {
            return back()->withErrors(['workers' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['workers' => $e->getMessage()]);
        }
        Activity::log($action, $message, $application);

        return back()->with('status', $message);
    }
}
