<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ActivityEntry;
use App\Models\Application;
use Throwable;

/**
 * Writes the audit log people read: one action, in plain words, with who did it, on which
 * website and from where. Callers pass names (a file path, a setting's key, a domain), never a
 * value or a secret. Logging never breaks the action it records.
 */
final class Activity
{
    /**
     * @param  ?int  $account  the hosting account, for an action on no website (a managed domain)
     */
    public static function log(string $action, string $summary, ?Application $application = null, string $outcome = 'ok', ?int $account = null): void
    {
        try {
            $actor = Actor::current();
            ActivityEntry::query()->create([
                'application_id' => $application?->id,
                'hosting_account_id' => $application->hosting_account_id ?? $account,
                'website' => $application?->slug,
                'user_id' => str_starts_with($actor, 'user:') ? (int) substr($actor, 5) : null,
                'actor' => mb_substr($actor, 0, 128),
                'action' => mb_substr($action, 0, 64),
                'summary' => mb_substr($summary, 0, 500),
                'outcome' => $outcome === 'ok' ? 'ok' : 'failed',
                'ip' => request()->ip(), // none in the queue worker or a command
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
