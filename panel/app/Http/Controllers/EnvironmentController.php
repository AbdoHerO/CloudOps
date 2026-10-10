<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\EnvFile;
use App\Models\Application;
use App\Support\Activity;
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

        $changed = self::changedKeys($current['content'], $content);
        Activity::log('env.file', $changed === '' ? 'Saved the settings file (no change)' : "Saved the settings file: {$changed}", $application);

        return redirect()->route('environment.edit', $application)->with('status', 'Environment saved'.self::applied($application, $written['refreshed']));
    }

    /** When the saved values take effect, as the end of the confirmation. */
    private static function applied(Application $application, bool $refreshed): string
    {
        return match (true) {
            $refreshed && $application->isNextJs() => '. The website restarted on the new values without downtime (a NEXT_PUBLIC_ value needs a new deployment).',
            $refreshed && $application->hasRuntime() => '. The app restarted on the new values without downtime.',
            $refreshed => '. The website uses it now.',
            $application->isStatic() => '. The next deployment builds with it.',
            default => '. It applies from the next deployment.',
        };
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
            "{$data['key']} saved", ['env.set', "Set the setting {$data['key']}"]);
    }

    public function unset(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{key: string} $data */
        $data = $request->validate(['key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/']]);
        if ($data['key'] === 'APP_KEY') {
            return back()->withErrors(['key' => 'APP_KEY cannot be removed.']);
        }

        return $this->apply($application, $agent, fn (string $content): string => EnvFile::remove($content, $data['key']),
            "{$data['key']} removed", ['env.unset', "Removed the setting {$data['key']}"]);
    }

    /**
     * Change the masked .env and write it back (every KEY=*** keeps its value).
     *
     * @param  callable(string): string  $change
     */
    /**
     * The names of the settings a file edit changed (never their values): added, removed, or with
     * a new value (a hidden value kept as *** is unchanged).
     */
    private static function changedKeys(string $before, string $after): string
    {
        $old = array_column(EnvFile::variables($before), 'value', 'key');
        $new = array_column(EnvFile::variables($after), 'value', 'key');
        $changed = [];
        foreach ($new as $key => $value) {
            if (! array_key_exists($key, $old) || ($value !== EnvFile::MASKED && $value !== $old[$key])) {
                $changed[] = (string) $key;
            }
        }
        $removed = array_map('strval', array_keys(array_diff_key($old, $new)));

        return implode('; ', array_filter([$changed === [] ? '' : 'changed '.implode(', ', $changed), $removed === [] ? '' : 'removed '.implode(', ', $removed)]));
    }

    /**
     * @param  array{0: string, 1: string}  $log  the audit log action and summary (names only, never a value)
     */
    private function apply(Application $application, Agent $agent, callable $change, string $done, array $log): RedirectResponse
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
        Activity::log($log[0], $log[1], $application);

        return redirect()->route('environment.edit', $application)->with('status', $done.self::applied($application, $written['refreshed']));
    }
}
