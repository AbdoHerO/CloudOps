<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Models\Server;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Create a CloudOps application through the agent (app.create) and record it in the panel.
 */
final class AppCreate extends Command
{
    protected $signature = 'cloudops:app:create
        {slug : lower-case identifier, e.g. shop}
        {hostnames* : one or more hostnames; the first is the primary}
        {--type=laravel : laravel or php}
        {--php=8.3 : PHP version}
        {--repo= : https:// URL without credentials, or git@host:path}
        {--branch=main : branch to deploy}';

    protected $description = 'Create a CloudOps application (Linux user, directories, deploy key, PHP-FPM pool, HTTP site)';

    public function handle(Agent $agent): int
    {
        $slug = (string) $this->argument('slug');
        /** @var list<string> $hostnames */
        $hostnames = array_values((array) $this->argument('hostnames'));
        $repo = (string) $this->option('repo');
        if ($repo === '') {
            $this->error('--repo is required');

            return self::FAILURE;
        }
        $params = [
            'slug' => $slug,
            'type' => (string) $this->option('type'),
            'php_version' => (string) $this->option('php'),
            'hostnames' => $hostnames,
            'repository' => ['url' => $repo, 'branch' => (string) $this->option('branch')],
        ];

        try {
            $created = $agent->createApplication($params);
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }

        $app = $created['application'];
        DB::transaction(function () use ($app, $hostnames): void {
            $record = Server::query()->firstOrFail()->applications()->create([
                'slug' => $app['slug'],
                'type' => $app['type'],
                'php_version' => $app['php_version'],
                'node_version' => $app['node_version'],
                'document_root' => $app['document_root'],
                'health_path' => $app['health_path'],
                'repository_url' => $app['repository']['url'],
                'repository_branch' => $app['repository']['branch'],
                'webhook_secret' => Application::newWebhookSecret(),
                'status' => 'created',
            ]);
            foreach ($hostnames as $i => $hostname) {
                $record->hostnames()->create(['hostname' => $hostname, 'is_primary' => $i === 0]);
            }
        });

        $this->info("Application {$slug} created (Linux user {$app['linux_user']}).");
        $this->line('Deploy key (add it to the repository as a read-only deploy key):');
        $this->line($created['deploy_key']['public_key']);
        $this->line('Fingerprint: '.$created['deploy_key']['fingerprint']);
        $this->line("Push webhook: php artisan cloudops:app:webhook {$slug} shows the endpoint and its secret.");

        return self::SUCCESS;
    }
}
