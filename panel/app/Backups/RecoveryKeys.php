<?php

declare(strict_types=1);

namespace App\Backups;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Models\BackupKey;
use App\Models\BackupStorage;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The backup encryption key and its replacement (D-23). A new recovery key is made as "pending":
 * copies keep using the current key until the owner confirms the new one is stored and the panel
 * has proven it. The previous key is never discarded: it is kept, encrypted like the current one,
 * so that every copy made with it stays readable until the retention removes it; it can be
 * forgotten only once no copy in the bucket needs it. Nothing in R2 is changed by any of this.
 *
 * Every failure is a RuntimeException whose message is safe to show, and leaves the keys as they
 * were.
 */
final class RecoveryKeys
{
    /** Above this many objects a listing may be cut short (the agent's limit is 5000). */
    private const LISTING_LIMIT = 4900;

    public function __construct(private readonly Agent $agent) {}

    /**
     * Make a new recovery key and keep it as pending. Nothing else changes.
     *
     * @return array{identity: string, recipient: string}
     */
    public function make(BackupStorage $storage): array
    {
        if (! $storage->exists || ! $storage->hasKey()) {
            throw new RuntimeException('There is no recovery key to replace yet: connect the bucket first, and a key is made then.');
        }
        try {
            $key = $this->agent->remoteKey();
        } catch (AgentException $e) {
            throw new RuntimeException('The new key could not be made: '.RemoteBackups::safe($e));
        }
        $identity = (string) ($key['identity'] ?? '');
        if ($identity === '') {
            throw new RuntimeException('The new key could not be made.');
        }
        $storage->forceFill(['pending_recipient' => $key['recipient'], 'pending_identity' => $identity, 'pending_created_at' => now()])->save();

        return ['identity' => $identity, 'recipient' => (string) $key['recipient']];
    }

    public function discard(BackupStorage $storage): void
    {
        $storage->forceFill(['pending_recipient' => null, 'pending_identity' => null, 'pending_created_at' => null])->save();
    }

    /**
     * Make the pending key the current one, after proving that:
     *  1. the new key and the current key both check (each private half gives its public half);
     *  2. the new key works through the bucket (a test object encrypted to it, read back,
     *     decrypted with it and compared);
     *  3. the copies in R2 can be listed, and which key each one needs is known.
     * Then, in one transaction, the current key is kept as a previous key and the new one becomes
     * current; both are read back from the database and checked again before the transaction is
     * committed. Any failure leaves everything as it was.
     *
     * @return array{previous: string, previous_copies: int, unknown_copies: int}
     */
    public function activate(BackupStorage $storage): array
    {
        if (! $storage->hasPendingKey()) {
            throw new RuntimeException('There is no new recovery key waiting. Make one first.');
        }
        if (! $storage->hasKey()) {
            throw new RuntimeException('There is no current recovery key to replace.');
        }
        if (! $storage->isConfigured() || $storage->connected_at === null) {
            throw new RuntimeException('Connect the bucket first: the new key is proven through it before it is used.');
        }
        $new = (string) $storage->pending_recipient;
        $newIdentity = (string) $storage->pending_identity;
        $old = (string) $storage->recipient;
        $oldIdentity = (string) $storage->identity;

        $this->check($newIdentity, $new, 'The new recovery key does not check');
        $this->check($oldIdentity, $old, 'The current recovery key does not check');
        try {
            $this->agent->remoteTestKey($storage->params(), $new, $newIdentity);
            $storage->countRequests(2, 2);
        } catch (AgentException $e) {
            throw new RuntimeException('The new key could not be proven through the bucket: '.RemoteBackups::safe($e));
        }
        $objects = $this->listAll($storage);

        try {
            DB::transaction(function () use ($storage, $new, $newIdentity, $old, $oldIdentity): void {
                $kept = BackupKey::query()->firstOrNew(['recipient' => $old]);
                $kept->forceFill(['identity' => $oldIdentity, 'origin' => $kept->exists ? $kept->origin : 'replaced',
                    'made_at' => $kept->made_at ?? $storage->key_created_at, 'retired_at' => now()])->save();
                $storage->forceFill(['recipient' => $new, 'identity' => $newIdentity, 'key_created_at' => $storage->pending_created_at ?? now(),
                    'key_confirmed_at' => now(), 'pending_recipient' => null, 'pending_identity' => null, 'pending_created_at' => null])->save();

                // read back as stored (decrypted from the database) and checked again
                $this->check((string) BackupKey::query()->findOrFail($kept->id)->identity, $old, 'The previous key could not be kept intact');
                $this->check((string) BackupStorage::query()->findOrFail($storage->id)->identity, $new, 'The new key could not be stored intact');
            });
        } catch (Throwable $e) {
            $storage->refresh();
            throw $e instanceof RuntimeException ? $e : new RuntimeException('The keys could not be switched: nothing was changed.');
        }

        RemoteBackups::recordKeyCounts($storage, $objects);
        $counts = self::countByKey($objects);

        return ['previous' => $old, 'previous_copies' => $counts[$old] ?? 0,
            'unknown_copies' => (int) $storage->unknown_key_copies];
    }

    /**
     * Take back a recovery key typed in (a new server, or an older key the owner still has). As
     * an older key, it only reads the copies made with it; as the current key, new copies are
     * encrypted to it, and the key it replaces is kept. No key is ever discarded.
     */
    public function import(BackupStorage $storage, string $identity, bool $asCurrent): string
    {
        try {
            $recipient = (string) $this->agent->remoteKey($identity)['recipient'];
        } catch (AgentException $e) {
            throw new RuntimeException(RemoteBackups::safe($e));
        }
        if ($storage->hasKey() && $recipient === $storage->recipient) {
            return 'This is already the current recovery key.';
        }
        $kept = BackupKey::query()->where('recipient', $recipient)->first();
        if ($storage->hasKey() && ! $asCurrent) {
            if ($kept !== null) {
                return 'CloudOps already keeps this key: the copies made with it can be read.';
            }
            BackupKey::query()->create(['recipient' => $recipient, 'identity' => $identity, 'origin' => 'imported']);
            $this->recount($storage);

            return 'Kept as an older key: the copies made with it can be checked and brought back. New copies still use the current key.';
        }
        if ($storage->hasKey() && $storage->isConfigured() && $storage->connected_at !== null) {
            try {
                $this->agent->remoteTestKey($storage->params(), $recipient, $identity);
                $storage->countRequests(2, 2);
            } catch (AgentException $e) {
                throw new RuntimeException('The key could not be proven through the bucket: '.RemoteBackups::safe($e).' Nothing was changed.');
            }
        }
        DB::transaction(function () use ($storage, $recipient, $identity, $kept): void {
            if ($storage->hasKey()) {
                $previous = BackupKey::query()->firstOrNew(['recipient' => (string) $storage->recipient]);
                $previous->forceFill(['identity' => (string) $storage->identity, 'origin' => $previous->exists ? $previous->origin : 'replaced',
                    'made_at' => $previous->made_at ?? $storage->key_created_at, 'retired_at' => now()])->save();
            }
            $kept?->delete();
            $storage->forceFill(['recipient' => $recipient, 'identity' => $identity, 'key_created_at' => $kept->made_at ?? now(), 'key_confirmed_at' => now(),
                'pending_recipient' => null, 'pending_identity' => null, 'pending_created_at' => null])->save();
        });
        $this->recount($storage);

        return 'Recovery key taken back: new copies are encrypted to it, and the copies made with it can be read.'
            .(BackupKey::query()->exists() ? ' The keys it replaces are kept for the copies made with them.' : '');
    }

    /**
     * Forget a kept key, only when the bucket can be listed and no copy in it needs that key (nor
     * any copy whose key cannot be told).
     */
    public function forget(BackupStorage $storage, BackupKey $key): void
    {
        if (! $storage->isConfigured() || $storage->connected_at === null) {
            throw new RuntimeException('Connect the bucket first: CloudOps checks that no copy needs this key before it forgets it.');
        }
        $objects = $this->listAll($storage);
        $needs = count(array_filter($objects, fn (array $o): bool => ($o['recipient'] ?? '') === $key->recipient));
        if ($needs > 0) {
            throw new RuntimeException("{$needs} ".($needs === 1 ? 'copy' : 'copies').' in R2 still need this key: it is kept until the retention removes them (or you delete them on the website\'s Backups page).');
        }
        $untold = count(array_filter($objects, fn (array $o): bool => ($o['recipient'] ?? '') === ''));
        if ($untold > 0) {
            throw new RuntimeException("{$untold} ".($untold === 1 ? 'copy' : 'copies').' in R2 could not be read to tell which key they need (an incomplete upload, or metadata that could not be read). Delete incomplete uploads on the website\'s Backups page, or try again: the key is kept until then.');
        }
        $key->delete();
        RemoteBackups::recordKeyCounts($storage, $objects);
    }

    /**
     * Every copy under the prefix, all websites. Refused when the listing fails or may be cut
     * short: a decision about keys is never taken on a partial view.
     *
     * @return list<array<string, mixed>>
     */
    private function listAll(BackupStorage $storage): array
    {
        try {
            $list = $this->agent->remoteList($storage->params());
        } catch (AgentException $e) {
            throw new RuntimeException('The copies in R2 could not be listed: '.RemoteBackups::safe($e).' Nothing was changed.');
        }
        $storage->countRequests(1 + intdiv($list['usage']['objects'], 1000), count($list['objects']));
        if ($list['usage']['objects'] >= self::LISTING_LIMIT) {
            throw new RuntimeException('The folder holds too many objects to check every copy at once. Nothing was changed.');
        }

        return $list['objects'];
    }

    /** Recount the copies per key when the bucket can be read; a failure keeps the last counts. */
    private function recount(BackupStorage $storage): void
    {
        if (! $storage->isConfigured() || $storage->connected_at === null) {
            return;
        }
        try {
            RemoteBackups::recordKeyCounts($storage, $this->agent->remoteList($storage->params())['objects']);
        } catch (AgentException) {
            // the page shows when the counts were last taken
        }
    }

    private function check(string $identity, string $recipient, string $what): void
    {
        try {
            $got = (string) $this->agent->remoteKey($identity)['recipient'];
        } catch (AgentException $e) {
            throw new RuntimeException("{$what}: ".RemoteBackups::safe($e).' Nothing was changed.');
        }
        if ($got !== $recipient) {
            throw new RuntimeException("{$what}: nothing was changed.");
        }
    }

    /**
     * Copies per key (public half). A copy that does not say was made with the current key.
     *
     * @param  list<array<string, mixed>>  $objects
     * @return array<string, int>
     */
    public static function countByKey(array $objects): array
    {
        $out = [];
        foreach ($objects as $o) {
            $r = (string) ($o['recipient'] ?? '');
            if ($r !== '') {
                $out[$r] = ($out[$r] ?? 0) + 1;
            }
        }

        return $out;
    }
}
