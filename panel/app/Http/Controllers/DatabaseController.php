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
 * An application's MySQL database. The agent generates every password and writes it to the
 * application's shared/.env; the panel never sees one.
 */
final class DatabaseController
{
    public function show(Application $application, Agent $agent): View
    {
        $database = null;
        $agentError = null;
        try {
            $database = $agent->databaseStatus($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.database', [
            'application' => $application, 'tab' => 'database', 'database' => $database, 'agentError' => $agentError,
        ]);
    }

    public function store(Application $application, Agent $agent): RedirectResponse
    {
        return $this->attempt(fn () => $agent->createDatabase($application->slug),
            "Database co_{$application->slug} created; its credentials are in the application's .env.", $application, ['database.create', "Created the database co_{$application->slug}"]);
    }

    public function rotate(Application $application, Agent $agent): RedirectResponse
    {
        return $this->attempt(fn () => $agent->rotateDatabasePassword($application->slug),
            'New database password generated and written to the application\'s .env.', $application, ['database.rotate', 'Reset the database password']);
    }

    public function destroy(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{confirm_database: string} $data */
        $data = $request->validate(['confirm_database' => ['required', 'string']]);
        if ($data['confirm_database'] !== $application->slug) {
            return back()->withErrors(['confirm_database' => 'Type the application name exactly to drop its database.']);
        }

        return $this->attempt(fn () => $agent->deleteDatabase($application->slug, $data['confirm_database']),
            'The database and its MySQL user were dropped.', $application, ['database.delete', "Deleted the database co_{$application->slug}"]);
    }

    /**
     * @param  array{0: string, 1: string}  $log  the audit log action and summary
     */
    private function attempt(callable $call, string $done, Application $application, array $log): RedirectResponse
    {
        try {
            $call();
        } catch (AgentError $e) {
            return back()->withErrors(['database' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['database' => $e->getMessage()]);
        }
        Activity::log($log[0], $log[1], $application);

        return back()->with('status', $done);
    }
}
