<?php

declare(strict_types=1);

namespace App\Applications;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Models\HostingAccount;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

/**
 * Creates and deletes applications through the agent and keeps the panel's records in step. The
 * agent does the work; nothing is recorded unless it succeeded.
 */
final class Provisioner
{
    public function __construct(private readonly Agent $agent) {}

    /**
     * Create the application, then (each optional) its database and the environment variables
     * given. A follow-up that fails leaves the application in place and is reported in
     * 'warnings': it can be done again from the application's pages.
     *
     * @param  list<string>  $hostnames  the first is the primary
     *                                   With $options['source'] = 'upload' the website has no repository ($repositoryUrl and $branch
     *                                   are ignored): it deploys from the files uploaded to its source folder.
     *                                   $options['account'] is the hosting account (default: the main account).
     * @param  array{name?: ?string, document_root?: ?string, health_path?: ?string, migrate_on_deploy?: bool, database?: bool, environment?: array<string, string>, workers?: int, scheduler?: bool, source?: string, account?: ?int}  $options
     * @return array{application: Application, linux_user: string, deploy_key: array{public_key: string, fingerprint: string}, warnings: list<string>}
     *
     * @throws AgentException
     */
    public function create(string $slug, string $type, string $phpVersion, array $hostnames, string $repositoryUrl, string $branch, array $options = []): array
    {
        $uploaded = ($options['source'] ?? 'git') === 'upload';
        $params = ['slug' => $slug, 'type' => $type, 'php_version' => $phpVersion, 'hostnames' => $hostnames];
        $params += $uploaded ? ['source' => 'upload'] : ['repository' => ['url' => $repositoryUrl, 'branch' => $branch]];
        foreach (['document_root', 'health_path'] as $key) {
            if (($options[$key] ?? null) !== null && $options[$key] !== '') {
                $params[$key] = $options[$key];
            }
        }
        $created = $this->agent->createApplication($params);
        $app = $created['application'];
        $laravel = $type === 'laravel';

        $record = DB::transaction(function () use ($app, $hostnames, $options, $laravel): Application {
            $record = Server::query()->firstOrFail()->applications()->create([
                'hosting_account_id' => ($options['account'] ?? null) ?? HostingAccount::main()->id,
                'slug' => $app['slug'],
                'name' => ($options['name'] ?? null) ?: null,
                'type' => $app['type'],
                'php_version' => $app['php_version'],
                'node_version' => $app['node_version'],
                'document_root' => $app['document_root'],
                'health_path' => $app['health_path'],
                'source' => ($app['source'] ?? 'git') === 'upload' ? 'upload' : 'git',
                'repository_url' => $app['repository']['url'] ?? '',
                'repository_branch' => $app['repository']['branch'] ?? 'upload',
                'webhook_secret' => Application::newWebhookSecret(),
                'migrate_on_deploy' => (bool) ($options['migrate_on_deploy'] ?? false),
                // Workers and the scheduler need a live release: started after the first deployment.
                'initial_workers' => $laravel && ($options['workers'] ?? 0) > 0 ? $options['workers'] : null,
                'initial_scheduler' => $laravel && ($options['scheduler'] ?? false) ? true : null,
                'status' => 'created',
            ]);
            foreach ($hostnames as $i => $hostname) {
                $record->hostnames()->create(['hostname' => $hostname, 'is_primary' => $i === 0]);
            }

            return $record;
        });

        $warnings = [];
        if ($options['database'] ?? false) {
            $this->attempt(fn () => $this->agent->createDatabase($slug), 'the database was not created', $warnings);
        }
        $vars = $options['environment'] ?? [];
        if ($vars !== []) {
            $this->attempt(function () use ($slug, $vars): void {
                $env = $this->agent->readEnvironment($slug);
                $this->agent->writeEnvironment($slug, EnvFile::set($env['content'], $vars), true);
            }, 'the environment variables were not written', $warnings);
        }

        return ['application' => $record, 'linux_user' => (string) $app['linux_user'], 'deploy_key' => $created['deploy_key'], 'warnings' => $warnings];
    }

    /**
     * @return list<string> what the agent removed
     *
     * @throws AgentException
     */
    public function delete(string $slug, string $confirm, bool $deleteBackups = false): array
    {
        $removed = $this->agent->deleteApplication($slug, $confirm, $deleteBackups);
        Application::query()->where('slug', $slug)->delete();

        return $removed;
    }

    /**
     * Remove an application and everything it runs, in the order the agent requires: queue
     * workers, scheduler, database (only when $dropDatabase), then the application. Stops at the
     * first refusal; what was already removed stays removed.
     *
     * @return list<string> what the agent removed
     *
     * @throws AgentException
     */
    public function remove(Application $application, string $confirm, bool $dropDatabase, bool $deleteBackups): array
    {
        $slug = $application->slug;
        $record = $this->agent->application($slug);
        $hasDatabase = ($record['database'] ?? null) !== null;
        if ($hasDatabase && ! $dropDatabase) {
            // Refused before anything is stopped, so a refusal changes nothing.
            throw new AgentError('precondition_failed', 'the application has a database: tick "drop the database" to delete it with the application');
        }
        $removed = [];
        $workers = is_array($record['workers'] ?? null) ? (int) ($record['workers']['count'] ?? 0) : 0;
        if ($workers > 0) {
            $this->agent->applyWorkers($slug, 0);
            $removed[] = "{$workers} queue worker(s)";
        }
        if (($record['scheduler'] ?? false) === true) {
            $this->agent->applyScheduler($slug, false);
            $removed[] = 'scheduler';
        }
        if ($hasDatabase) {
            $this->agent->deleteDatabase($slug, $confirm);
            $removed[] = 'database and MySQL user';
        }

        return [...$removed, ...$this->delete($slug, $confirm, $deleteBackups)];
    }

    /**
     * @param  callable(): mixed  $call
     * @param  list<string>  $warnings
     */
    private function attempt(callable $call, string $what, array &$warnings): void
    {
        try {
            $call();
        } catch (AgentError $e) {
            $warnings[] = "{$what}: {$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $warnings[] = "{$what}: {$e->getMessage()}";
        }
    }
}
