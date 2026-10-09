<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Backups\RemoteBackups;
use App\Models\Application;
use App\Models\BackupKey;
use App\Models\BackupStorage;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings → Kept backups, for administrators: the backups of websites that no longer exist
 * (deleted with their backups kept), on this server and in R2. They belong to no website, so no
 * website page shows them; here they can be checked and deleted, each by exact name with the
 * former website's identifier typed as confirmation. A website made again with the same
 * identifier can adopt them (administrators only, when it is created).
 */
final class KeptBackupsController
{
    private const ID = '/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$/';

    private const SLUG = '/^[a-z][a-z0-9-]{1,24}[a-z0-9]$/';

    public function index(Agent $agent): View
    {
        $local = null;
        $localError = null;
        try {
            $local = $agent->keptBackups();
        } catch (AgentException $e) {
            $localError = RemoteBackups::safe($e);
        }
        $storage = BackupStorage::current();
        $remote = null;
        $remoteError = null;
        if ($storage->isConfigured() && $storage->connected_at !== null) {
            try {
                $live = Application::query()->pluck('slug')->all();
                $objects = $agent->remoteList($storage->params())['objects'];
                $storage->countRequests(1, count($objects));
                $remote = collect($objects)->reject(fn (array $o): bool => in_array($o['slug'], $live, true))
                    ->groupBy('slug')->map(fn ($copies) => $copies->sortByDesc('id')->values()->all())->sortKeys()->all();
            } catch (AgentException $e) {
                $remoteError = RemoteBackups::safe($e);
            }
        }

        return view('settings.kept-backups', ['local' => $local, 'localError' => $localError, 'remote' => $remote, 'remoteError' => $remoteError, 'storage' => $storage]);
    }

    public function destroyLocal(Request $request, Agent $agent): RedirectResponse
    {
        [$slug, $id] = $this->target($request, false);
        if ($request->input('confirm') !== $slug) {
            return back()->withErrors(['confirm' => 'Type the former website\'s identifier exactly to delete its kept backups.']);
        }
        try {
            $deleted = $agent->deleteKeptBackups($slug, $id, $slug);
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => RemoteBackups::safe($e)]);
        }
        $n = count($deleted);
        Activity::log('backup.kept', "Deleted {$n} kept ".($n === 1 ? 'backup' : 'backups')." of the former website {$slug} (on this server)");

        return back()->with('status', "Deleted {$n} kept ".($n === 1 ? 'backup' : 'backups')." of {$slug} from this server.");
    }

    public function verifyRemote(Request $request, Agent $agent): RedirectResponse
    {
        [$slug, $id] = $this->target($request, true);
        $storage = BackupStorage::current();
        try {
            $copy = $this->copies($agent, $storage, $slug)[$id] ?? null;
            if ($copy === null) {
                return back()->withErrors(['backup' => "There is no off-server copy {$id} of {$slug}."]);
            }
            $identity = $storage->identityFor(isset($copy['recipient']) ? (string) $copy['recipient'] : null);
            if ($identity === null) {
                return back()->withErrors(['backup' => 'This copy was encrypted with a recovery key CloudOps does not have ('.BackupKey::fingerprint((string) $copy['recipient']).').']);
            }
            $agent->remoteVerify($storage->params(), $identity, $slug, (string) $id);
            $storage->countRequests(0, 2);
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => "The off-server copy {$id} of {$slug} did not check: ".RemoteBackups::safe($e)]);
        }
        Activity::log('backup.kept', "Checked the off-server copy {$id} of the former website {$slug}: downloaded, decrypted, every checksum matches");

        return back()->with('status', "The off-server copy {$id} of {$slug} is good: downloaded, decrypted and every checksum matches.");
    }

    public function destroyRemote(Request $request, Agent $agent): RedirectResponse
    {
        [$slug, $id] = $this->target($request, false);
        if ($request->input('confirm') !== $slug) {
            return back()->withErrors(['confirm' => 'Type the former website\'s identifier exactly to delete its off-server copies.']);
        }
        $storage = BackupStorage::current();
        $deleted = 0;
        try {
            foreach ($this->copies($agent, $storage, $slug) as $copyId => $copy) {
                if ($id !== null && $copyId !== $id) {
                    continue;
                }
                $agent->remoteDelete($storage->params(), $slug, (string) $copyId);
                $deleted++;
            }
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => RemoteBackups::safe($e)." ({$deleted} deleted before)"]);
        }
        if ($id !== null && $deleted === 0) {
            return back()->withErrors(['backup' => "There is no off-server copy {$id} of {$slug}."]);
        }
        Activity::log('backup.kept', "Deleted {$deleted} off-server ".($deleted === 1 ? 'copy' : 'copies')." of the former website {$slug} (R2)");

        return back()->with('status', "Deleted {$deleted} off-server ".($deleted === 1 ? 'copy' : 'copies')." of {$slug} from R2.");
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function target(Request $request, bool $needId): array
    {
        /** @var array{slug: string, backup_id?: ?string} $data */
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:'.self::SLUG],
            'backup_id' => [$needId ? 'required' : 'nullable', 'string', 'regex:'.self::ID],
        ]);
        abort_if(Application::query()->where('slug', $data['slug'])->exists(), 422, 'This website exists: manage its backups on its own page.');

        return [$data['slug'], $data['backup_id'] ?? null];
    }

    /**
     * The off-server copies of a former website, by id.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws AgentException
     */
    private function copies(Agent $agent, BackupStorage $storage, string $slug): array
    {
        abort_unless($storage->isConfigured(), 422, 'The off-server storage is not connected.');
        $objects = $agent->remoteList($storage->params(), $slug)['objects'];
        $storage->countRequests(1, count($objects));

        return collect($objects)->filter(fn (array $o): bool => $o['slug'] === $slug)->keyBy(fn (array $o): string => (string) $o['id'])->all();
    }
}
