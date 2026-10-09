<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Deployments\Deployer;
use App\Models\Application;
use App\Models\WebhookDelivery;
use App\Support\Activity;
use App\Support\Actor;
use App\Webhooks\Signature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The only public route of the panel: a signed push from GitHub or GitLab queues a deployment.
 *
 * Unknown applications and bad signatures get the same answer, so the endpoint does not reveal
 * which applications exist. Nothing is recorded before the signature is verified, payloads are
 * never stored, and a replayed delivery is refused.
 */
final class WebhookController
{
    public const MAX_BYTES = 1024 * 1024;

    private const ZERO_SHA = '0000000000000000000000000000000000000000';

    public function __invoke(Request $request, string $provider, string $slug, Deployer $deployer): JsonResponse
    {
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BYTES) {
            return $this->answer(413, 'payload too large');
        }

        $app = Application::query()->where('slug', $slug)->first();
        $secret = $app?->webhook_secret;
        $signed = is_string($secret) && match ($provider) {
            'github' => Signature::github((string) $request->header('X-Hub-Signature-256', ''), $body, $secret),
            'gitlab' => Signature::gitlab((string) $request->header('X-Gitlab-Token', ''), $secret),
            default => false,
        };
        if ($app === null || ! $signed) {
            return $this->answer(403, 'invalid signature');
        }

        [$event, $deliveryId] = $provider === 'github'
            ? [(string) $request->header('X-GitHub-Event', ''), (string) $request->header('X-GitHub-Delivery', '')]
            : [(string) $request->header('X-Gitlab-Event', ''), (string) $request->header('X-Gitlab-Event-UUID', '')];
        if (preg_match('/^[A-Za-z0-9-]{1,100}$/', $deliveryId) !== 1) {
            // No usable delivery id: a re-delivery of the same body is still recognised.
            $deliveryId = 'sha256-'.substr(hash('sha256', $body), 0, 64);
        }

        try {
            $delivery = $app->webhookDeliveries()->create([
                'provider' => $provider, 'delivery_id' => $deliveryId, 'event' => mb_substr($event, 0, 64), 'outcome' => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->answer(200, 'duplicate delivery ignored');
        }

        if ($event === 'ping') {
            return $this->finish($delivery, 200, 'ping', 'pong');
        }
        if (! in_array($event, ['push', 'Push Hook'], true)) {
            return $this->finish($delivery, 202, 'ignored_event', 'event ignored');
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return $this->finish($delivery, 400, 'invalid_payload', 'payload is not JSON');
        }
        if ($app->isUploaded()) {
            return $this->finish($delivery, 202, 'ignored_source', 'this website deploys from its uploaded files, not from Git');
        }
        if (($payload['ref'] ?? null) !== 'refs/heads/'.$app->repository_branch) {
            return $this->finish($delivery, 202, 'ignored_branch', 'push to another branch ignored');
        }
        if (($payload['deleted'] ?? false) === true || ($payload['after'] ?? null) === self::ZERO_SHA) {
            return $this->finish($delivery, 202, 'ignored_deletion', 'branch deletion ignored');
        }

        $deployment = $deployer->queue($app, 'webhook', 'webhook:'.$provider);
        $delivery->update(['outcome' => 'queued', 'deployment_id' => $deployment->id]);
        Actor::actingAs('webhook:'.$provider, fn () => Activity::log('deploy.start', "A {$provider} push started deployment #{$deployment->id}", $app));

        return response()->json(['message' => 'deployment queued', 'deployment' => $deployment->id], 202);
    }

    private function finish(WebhookDelivery $delivery, int $status, string $outcome, string $message): JsonResponse
    {
        $delivery->update(['outcome' => $outcome]);

        return $this->answer($status, $message);
    }

    private function answer(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
