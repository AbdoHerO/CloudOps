<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\EnvFile;
use App\Applications\Provisioner;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Support\Access;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Applications: list, create, overview, delete. Everything that touches the server goes through
 * the agent, which validates again and refuses what CloudOps does not own.
 */
final class ApplicationController
{
    /** The hostname pattern of contracts/schemas/common.schema.json. */
    public const HOSTNAME = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';

    /** The gitUrl pattern of contracts/schemas/common.schema.json (no credentials, no file://). */
    public const GIT_URL = '/^(https:\/\/[A-Za-z0-9.-]+(:[0-9]{1,5})?\/[A-Za-z0-9._~\/-]+|git@[A-Za-z0-9.-]+:[A-Za-z0-9._~\/-]+)$/';

    public const BRANCH = '/^[A-Za-z0-9_][A-Za-z0-9._\/-]{0,99}$/';

    public const HEALTH_PATH = '/^\/[A-Za-z0-9._~\/-]{0,199}$/';

    public function index(): View
    {
        return view('applications.index', [
            'applications' => Access::websites()->with(['hostnames', 'deployments' => fn ($q) => $q->latest('id')->limit(1)])->orderBy('slug')->get(),
        ]);
    }

    public function create(Agent $agent): View
    {
        $capacity = null;
        $zones = [];
        try {
            $capacity = Access::user()->is_admin ? $agent->capacity() : null; // the server's capacity is the administrator's
            $zones = Access::suggestedZones($agent->tlsStatus()['zones']);
        } catch (AgentException) {
            // The form works without them; the agent refuses beyond its limits anyway.
        }

        return view('applications.create', ['capacity' => $capacity, 'zones' => $zones, 'accounts' => Access::user()->creatableAccounts()]);
    }

    public function store(Request $request, Provisioner $provisioner): RedirectResponse
    {
        /** @var array{name?: ?string, slug: string, type: string, php_version?: ?string, primary_domain: string, additional_domains?: ?string, document_root?: ?string, health_path?: ?string, repository_url: string, branch: string, database?: ?string, migrate_on_deploy?: ?string, workers?: ?string, scheduler?: ?string, environment?: ?string, memory_mb?: ?string} $data */
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'slug' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,24}[a-z0-9]$/', 'not_in:create,import'],
            'type' => ['required', 'in:'.implode(',', array_keys(Application::TYPES))],
            // A static or Next.js website runs no PHP; the agent's record still names the version.
            'php_version' => ['nullable', 'required_if:type,laravel,php', 'in:8.3'],
            'primary_domain' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME],
            'additional_domains' => ['nullable', 'string', 'max:2300'],
            // PHP websites: public/ or the root; a static website: also a build output folder (a
            // Next.js website or a Node.js app has none: what the wizard sends is not used).
            'document_root' => ['nullable', in_array($request->input('type'), ['static', 'nextjs', 'node'], true) ? 'in:'.implode(',', SettingsController::STATIC_ROOTS) : 'in:public,.'],
            'spa_fallback' => ['nullable', 'boolean'],
            'memory_mb' => ['nullable', 'integer', 'in:'.implode(',', SettingsController::MEMORY_CHOICES)],
            'health_path' => ['nullable', 'string', 'max:200', 'regex:'.self::HEALTH_PATH, 'not_regex:/\.\./'],
            'repository_url' => ['required', 'string', 'max:300', 'regex:'.self::GIT_URL, 'not_regex:/\.\./'],
            'branch' => ['required', 'string', 'max:100', 'regex:'.self::BRANCH, 'not_regex:/\.\./'],
            'database' => ['nullable', 'boolean'],
            'migrate_on_deploy' => ['nullable', 'boolean'],
            'workers' => ['nullable', 'integer', 'min:0', 'max:4'],
            'scheduler' => ['nullable', 'boolean'],
            'environment' => ['nullable', 'string', 'max:16000'],
        ], [
            'repository_url.regex' => 'The repository must be https://host/path or git@host:path, without credentials.',
            'primary_domain.regex' => 'The primary domain must be a lower-case hostname such as shop.example.com.',
        ]);
        $hostnames = [$data['primary_domain']];
        foreach (array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['additional_domains'] ?? '')) ?: [])) as $h) {
            if (preg_match(self::HOSTNAME, $h) !== 1) {
                return back()->withInput()->withErrors(['additional_domains' => "{$h} is not a valid hostname."]);
            }
            if (! in_array($h, $hostnames, true)) {
                $hostnames[] = $h;
            }
        }
        if (count($hostnames) > 10) {
            return back()->withInput()->withErrors(['additional_domains' => 'An application has at most 10 hostnames.']);
        }
        $account = Access::newWebsiteAccount($request);
        if ($account === null) {
            return back()->withInput()->withErrors(['account' => 'Choose one of your hosting accounts.']);
        }
        if (($taken = Access::hostnameTaken($hostnames) ?? Access::domainRefusal($hostnames, $account->id)) !== null) {
            return back()->withInput()->withErrors(['primary_domain' => $taken]);
        }
        [$vars, $problem] = EnvFile::parseAssignments((string) ($data['environment'] ?? ''));
        if ($problem !== null) {
            return back()->withInput()->withErrors(['environment' => $problem]);
        }
        $laravel = $data['type'] === 'laravel';
        try {
            $created = $provisioner->create($data['slug'], $data['type'], $data['php_version'] ?? '8.3', $hostnames, $data['repository_url'], $data['branch'], [
                'name' => $data['name'] ?? null,
                // A Next.js website or a Node.js app is served by its process: no public folder to choose.
                'document_root' => in_array($data['type'], ['nextjs', 'node'], true) ? null : ($data['document_root'] ?? null),
                'health_path' => $data['health_path'] ?? null,
                'migrate_on_deploy' => $laravel && $request->boolean('migrate_on_deploy'),
                // A static website runs no code on the server: it has no database.
                'database' => $data['type'] !== 'static' && $request->boolean('database'),
                'environment' => $vars,
                'workers' => $laravel ? (int) ($data['workers'] ?? 0) : 0,
                'scheduler' => $laravel && $request->boolean('scheduler'),
                'spa_fallback' => $data['type'] === 'static' && $request->boolean('spa_fallback'),
                'memory_mb' => in_array($data['type'], ['nextjs', 'node'], true) && ($data['memory_mb'] ?? null) !== null ? (int) $data['memory_mb'] : null,
                'account' => $account->id,
                'adopt_backups' => Access::user()->is_admin && $request->boolean('adopt_backups'),
            ]);
        } catch (AgentError $e) {
            return back()->withInput()->withErrors(['slug' => Access::refusal($e)])->with('offer_adopt', Access::offersAdoption($e));
        } catch (AgentException $e) {
            return back()->withInput()->withErrors(['slug' => $e->getMessage()]);
        }

        Activity::log('website.create', "Created the website {$data['slug']} (".implode(', ', $hostnames).', from Git)', $created['application']);
        $redirect = redirect()->route('applications.show', $created['application'])
            ->with('status', "Application {$data['slug']} created. Add the deploy key below to the repository (read-only), point the domain at this server, then deploy.");

        return $created['warnings'] === [] ? $redirect : $redirect->withErrors(['create' => $created['warnings']]);
    }

    public function show(Application $application, Agent $agent): View
    {
        $application->load('hostnames');
        $releases = null;
        $deployKey = null;
        $record = null;
        $runtime = null;
        $agentError = null;
        try {
            $record = $agent->application($application->slug);
            $releases = $agent->deployments($application->slug, 5);
            $deployKey = $agent->deployKey($application->slug);
            $runtime = $application->hasRuntime() ? $agent->runtimeStatus($application->slug) : null;
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }
        $current = $releases['current_release'] ?? null;
        $previous = null;
        foreach (array_reverse($releases['releases'] ?? []) as $release) {
            if ($current !== null && $release < $current) {
                $previous = $release;
                break;
            }
        }

        return view('applications.show', [
            'application' => $application,
            'tab' => 'overview',
            'record' => $record,
            'runtime' => $runtime,
            'currentRelease' => $current ?? $application->current_release,
            'previousRelease' => $previous,
            'deployKey' => $deployKey,
            'lastDeployment' => $application->deployments()->latest('id')->first(),
            'activity' => ActivityEntry::query()->with('user')->where('application_id', $application->id)->latest('id')->limit(6)->get(),
            'health' => $application->healthChecks()->latest('checked_at')->first(),
            'agentError' => $agentError,
            'webhookBase' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    public function destroy(Request $request, Application $application, Provisioner $provisioner): RedirectResponse
    {
        /** @var array{confirm: string} $data */
        $data = $request->validate(['confirm' => ['required', 'string']]);
        if ($data['confirm'] !== $application->slug) {
            return back()->withErrors(['confirm' => 'Type the application name exactly to delete it.']);
        }
        try {
            $removed = $provisioner->remove($application, $data['confirm'], $request->boolean('drop_database'), $request->boolean('delete_backups'));
        } catch (AgentError $e) {
            return back()->withErrors(['confirm' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }
        AuditEvent::record(Actor::current(), 'panel.application.delete', 'ok');
        Activity::log('website.delete', "Deleted the website {$application->slug}".($request->boolean('drop_database') ? ', its database' : '')
            .($request->boolean('delete_backups') ? ' and its backups' : ''), $application);

        return redirect()->route('applications.index')
            ->with('status', "Application {$application->slug} deleted (".count($removed).' item(s) removed'.($request->boolean('delete_backups') ? ', backups included' : ', backups kept').').');
    }
}
