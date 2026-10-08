<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * Show an application's webhook endpoints and secret, or rotate the secret. The secret is shown
 * here, on the owner's terminal, and is stored only encrypted in the panel database.
 */
final class AppWebhook extends Command
{
    protected $signature = 'cloudops:app:webhook {slug} {--rotate : replace the secret; the old one stops working at once}';

    protected $description = 'Show or rotate the push webhook secret of an application';

    public function handle(): int
    {
        $app = Application::query()->where('slug', (string) $this->argument('slug'))->first();
        if ($app === null) {
            $this->error('No such application.');

            return self::FAILURE;
        }
        if ((bool) $this->option('rotate') || ! is_string($app->webhook_secret) || $app->webhook_secret === '') {
            $app->update(['webhook_secret' => Application::newWebhookSecret()]);
            AuditEvent::record(Actor::current(), 'panel.webhook.rotate', 'ok');
            $this->info('A new webhook secret was generated.');
        }
        $base = rtrim((string) config('app.url'), '/');
        $this->line('Branch: '.$app->repository_branch.' (pushes to other branches are ignored)');
        $this->line("GitHub: {$base}/hooks/github/{$app->slug}  (content type application/json, secret below, event: push)");
        $this->line("GitLab: {$base}/hooks/gitlab/{$app->slug}  (secret token below, trigger: push events)");
        $this->line('Secret: '.$app->webhook_secret);

        return self::SUCCESS;
    }
}
