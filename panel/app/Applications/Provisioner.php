<?php

declare(strict_types=1);

namespace App\Applications;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Domains\DnsRecords;
use App\Domains\Hostnames;
use App\Models\Application;
use App\Models\BackupStorage;
use App\Models\HostingAccount;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

/**
 * Creates and deletes applications through the agent and keeps the panel's records in step. The
 * agent does the work; nothing is recorded unless it succeeded.
 */
final class Provisioner
{
    public function __construct(private readonly Agent $agent, private readonly DnsRecords $dns) {}

    /**
     * Create the application, then (each optional) its database and the environment variables
     * given. A follow-up that fails leaves the application in place and is reported in
     * 'warnings': it can be done again from the application's pages.
     *
     * @param  list<string>  $hostnames  the first is the primary
     *                                   With $options['source'] = 'upload' the website has no repository ($repositoryUrl and $branch
     *                                   are ignored): it deploys from the files uploaded to its source folder.
     *                                   $options['account'] is the hosting account (default: the main account).
     *                                   $options['adopt_backups'] gives this website the backups kept from an earlier website of the
     *                                   same name (administrators only, decided by the caller); without it such backups, on the
     *                                   server or in R2, refuse the name: they would appear as this website's.
     *                                   $options['spa_fallback'] (static websites) and $options['memory_mb'] (Next.js websites, Node.js apps)
     *                                   are passed to the agent as they are.
     * @param  array{name?: ?string, document_root?: ?string, health_path?: ?string, migrate_on_deploy?: bool, database?: bool, environment?: array<string, string>, workers?: int, scheduler?: bool, source?: string, account?: ?int, adopt_backups?: bool, spa_fallback?: bool, memory_mb?: ?int}  $options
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
        if ($type === 'static' && ($options['spa_fallback'] ?? false)) {
            $params['spa_fallback'] = true;
        }
        if (in_array($type, ['nextjs', 'node'], true) && ($options['memory_mb'] ?? null) !== null) {
            $params['memory_mb'] = $options['memory_mb'];
        }
        $adopt = (bool) ($options['adopt_backups'] ?? false);
        if ($adopt) {
            $params['adopt_backups'] = true;
        } else {
            $this->refuseKeptRemoteCopies($slug);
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
        foreach ($hostnames as $hostname) {
            // Under a managed domain with Cloudflare DNS connected, the address gets its record.
            $note = $this->dns->ensure($hostname);
            if ($note !== null && str_contains($note, 'not created')) {
                $warnings[] = "{$hostname}: {$note}";
            }
        }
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
     * Off-server copies (R2) of an earlier website with this name would be listed as the new
     * website's: refuse the name unless they are adopted on purpose. When the storage cannot be
     * listed, the name is refused too (nothing is decided on a partial view).
     *
     * @throws AgentError
     */
    private function refuseKeptRemoteCopies(string $slug): void
    {
        $storage = BackupStorage::current();
        if (! $storage->isConfigured() || $storage->connected_at === null) {
            return;
        }
        try {
            $copies = $this->agent->remoteList($storage->params(), $slug)['objects'];
        } catch (AgentException) {
            throw new AgentError('operation_failed', "the off-server storage could not be checked for copies of an earlier website named {$slug}: try again in a minute");
        }
        if ($copies !== []) {
            throw new AgentError('conflict', 'off-server copies of an earlier website named '.$slug.' are kept in R2: delete them first (Settings → Kept backups), or reuse them explicitly');
        }
    }

    /**
     * @return list<string> what the agent removed
     *
     * @throws AgentException
     */
    public function delete(string $slug, string $confirm, bool $deleteBackups = false): array
    {
        $record = Application::query()->where('slug', $slug)->first();
        $hostnames = $record !== null ? Hostnames::ordered($record) : [];
        $removed = $this->agent->deleteApplication($slug, $confirm, $deleteBackups);
        Application::query()->where('slug', $slug)->delete();
        // Its addresses' DNS records that CloudOps made go with it (never the domain's own name or www).
        foreach ($hostnames as $hostname) {
            if (($note = $this->dns->remove($hostname)) !== null) {
                $removed[] = "{$hostname}: {$note}";
            }
        }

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
        if (! $deleteBackups) {
            // The backups are kept: a final one first, so they end with the website as it was
            // (database included). A failure stops here, before anything is removed.
            $final = $this->agent->runBackup($slug);
            $removed[] = "nothing yet: a final backup {$final['id']} was taken and is kept";
            $this->copyFinalBackup($slug, (string) $final['id'], $removed);
        }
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
     * Copy the final backup off the server too, when off-server copies are on (best effort: the
     * local one is kept either way).
     *
     * @param  list<string>  $removed
     */
    private function copyFinalBackup(string $slug, string $id, array &$removed): void
    {
        $storage = BackupStorage::current();
        if (! $storage->canUpload()) {
            return;
        }
        try {
            $this->agent->remoteUpload($storage->params(), (string) $storage->recipient, $slug, $id);
            $removed[] = "the final backup {$id} was also copied to R2, encrypted";
        } catch (AgentException) {
            $removed[] = "the final backup {$id} could not be copied to R2 (it is kept on the server)";
        }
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
