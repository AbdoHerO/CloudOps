<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\EnvFile;
use App\Models\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The application's shared/.env, edited masked: the agent replaces every secret value with ***
 * before the panel sees it, and keeps the current value of every KEY=*** line when it is saved.
 * The panel never holds a password, a key or a token it did not just receive from the owner.
 */
final class EnvironmentController
{
    public function edit(Application $application, Agent $agent): View
    {
        $env = null;
        $agentError = null;
        try {
            $env = $agent->readEnvironment($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.environment', [
            'application' => $application, 'tab' => 'environment', 'env' => $env, 'agentError' => $agentError,
        ]);
    }

    public function update(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{content: ?string} $data */
        $data = $request->validate(['content' => ['present', 'nullable', 'string', 'max:65536']]);
        $content = str_replace("\r\n", "\n", (string) ($data['content'] ?? ''));
        if ($content !== '' && ! str_ends_with($content, "\n")) {
            $content .= "\n"; // the form's input arrives trimmed
        }
        try {
            $current = $agent->readEnvironment($application->slug);
            $problem = EnvFile::problem($content, $current['masked_keys']);
            if ($problem !== null) {
                return back()->withErrors(['content' => $problem]);
            }
            $written = $agent->writeEnvironment($application->slug, $content, true);
        } catch (AgentError $e) {
            return back()->withErrors(['content' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['content' => $e->getMessage()]);
        }

        return redirect()->route('environment.edit', $application)->with('status', 'Environment saved'
            .($written['refreshed'] ? '; the live release\'s configuration cache was rebuilt.' : '; it applies from the next deployment.'));
    }
}
