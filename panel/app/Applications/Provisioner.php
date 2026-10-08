<?php

declare(strict_types=1);

namespace App\Applications;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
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
     * @param  list<string>  $hostnames  the first is the primary
     * @return array{application: Application, linux_user: string, deploy_key: array{public_key: string, fingerprint: string}}
     *
     * @throws AgentException
     */
    public function create(string $slug, string $type, string $phpVersion, array $hostnames, string $repositoryUrl, string $branch): array
    {
        $created = $this->agent->createApplication([
            'slug' => $slug, 'type' => $type, 'php_version' => $phpVersion, 'hostnames' => $hostnames,
            'repository' => ['url' => $repositoryUrl, 'branch' => $branch],
        ]);
        $app = $created['application'];

        $record = DB::transaction(function () use ($app, $hostnames): Application {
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

            return $record;
        });

        return ['application' => $record, 'linux_user' => (string) $app['linux_user'], 'deploy_key' => $created['deploy_key']];
    }

    /**
     * @return list<string> what the agent removed
     *
     * @throws AgentException
     */
    public function delete(string $slug, string $confirm): array
    {
        $removed = $this->agent->deleteApplication($slug, $confirm);
        Application::query()->where('slug', $slug)->delete();

        return $removed;
    }
}
