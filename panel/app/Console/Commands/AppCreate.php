<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\Provisioner;
use Illuminate\Console\Command;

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

    public function handle(Provisioner $provisioner): int
    {
        $slug = (string) $this->argument('slug');
        /** @var list<string> $hostnames */
        $hostnames = array_values((array) $this->argument('hostnames'));
        $repo = (string) $this->option('repo');
        if ($repo === '') {
            $this->error('--repo is required');

            return self::FAILURE;
        }

        try {
            $created = $provisioner->create($slug, (string) $this->option('type'), (string) $this->option('php'),
                $hostnames, $repo, (string) $this->option('branch'));
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }

        $this->info("Application {$slug} created (Linux user {$created['linux_user']}).");
        $this->line('Deploy key (add it to the repository as a read-only deploy key):');
        $this->line($created['deploy_key']['public_key']);
        $this->line('Fingerprint: '.$created['deploy_key']['fingerprint']);
        $this->line("Push webhook: php artisan cloudops:app:webhook {$slug} shows the endpoint and its secret.");

        return self::SUCCESS;
    }
}
