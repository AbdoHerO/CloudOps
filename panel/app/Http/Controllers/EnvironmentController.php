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

    /**
     * Add or change one variable (the other values, secrets included, stay as they are).
     */
    public function set(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{key: string, value: ?string} $data */
        $data = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'value' => ['nullable', 'string', 'max:4000', 'not_regex:/[\r\n]/'],
        ], ['key.regex' => 'Use capital letters, digits and underscores, starting with a letter (for example MAIL_HOST).']);
        $value = (string) ($data['value'] ?? '');
        if ($value === EnvFile::MASKED) {
            return back()->withErrors(['value' => '*** stands for a hidden value; type the real value.']);
        }
        if ($data['key'] === 'APP_KEY') {
            return back()->withErrors(['key' => 'APP_KEY was generated when the website was created and must not change: encrypted data and sessions depend on it.']);
        }

        return $this->apply($application, $agent, fn (string $content): string => EnvFile::set($content, [$data['key'] => EnvFile::quote($value)]),
            "{$data['key']} saved");
    }

    public function unset(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{key: string} $data */
        $data = $request->validate(['key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/']]);
        if ($data['key'] === 'APP_KEY') {
            return back()->withErrors(['key' => 'APP_KEY cannot be removed.']);
        }

        return $this->apply($application, $agent, fn (string $content): string => EnvFile::remove($content, $data['key']),
            "{$data['key']} removed");
    }

    /**
     * Change the masked .env and write it back (every KEY=*** keeps its value).
     *
     * @param  callable(string): string  $change
     */
    private function apply(Application $application, Agent $agent, callable $change, string $done): RedirectResponse
    {
        try {
            $current = $agent->readEnvironment($application->slug);
            $content = $change($current['content']);
            $problem = EnvFile::problem($content, $current['masked_keys']);
            if ($problem !== null) {
                return back()->withErrors(['key' => $problem]);
            }
            $written = $agent->writeEnvironment($application->slug, $content, true);
        } catch (AgentError $e) {
            return back()->withErrors(['key' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['key' => $e->getMessage()]);
        }

        return redirect()->route('environment.edit', $application)->with('status', $done
            .($written['refreshed'] ? '. The website uses it now.' : '. It applies from the next deployment.'));
    }
}
