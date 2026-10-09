<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Backups\RemoteBackups;
use App\Jobs\RunBackupTask;
use App\Models\Application;
use App\Models\BackupStorage;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Back up now and restore. Both are queued: a large database takes longer than a web request.
 */
final class BackupController
{
    public function index(Application $application, Agent $agent): View
    {
        $list = null;
        $agentError = null;
        try {
            $list = $agent->backupList($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }
        // The off-server copies (R2), read with the panel's settings: the browser never sees them.
        $storage = BackupStorage::current();
        $remote = null;
        $remoteError = null;
        if ($storage->isConfigured() && $storage->connected_at !== null) {
            try {
                $remote = $agent->remoteList($storage->params(), $application->slug)['objects'];
                $storage->countRequests(1, count($remote));
            } catch (AgentException $e) {
                $remoteError = RemoteBackups::safe($e);
            }
        }

        return view('applications.backups', [
            'application' => $application, 'tab' => 'backups',
            'backups' => $list['backups'] ?? null,
            'destination' => $list['destination'] ?? ['kind' => 'local', 'off_server' => false],
            'storage' => $storage, 'remote' => $remote, 'remoteError' => $remoteError,
            'backupRuns' => $application->backupRuns()->latest('id')->limit(10)->get(),
            'agentError' => $agentError,
        ]);
    }

    public function store(Application $application): RedirectResponse
    {
        $run = $application->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => Actor::current()]);
        RunBackupTask::dispatch($run->id);

        Activity::log('backup.start', 'Started a backup', $application);

        return back()->with('status', 'Backup queued.');
    }

    public function restore(Request $request, Application $application): RedirectResponse
    {
        /** @var array{backup_id: string, confirm_restore: string} $data */
        $data = $request->validate([
            'backup_id' => ['required', 'string', 'regex:/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$/'],
            'confirm_restore' => ['required', 'string'],
        ]);
        if ($data['confirm_restore'] !== $application->slug) {
            return back()->withErrors(['confirm_restore' => 'Type the application name exactly to restore over its data.']);
        }
        $run = $application->backupRuns()->create([
            'kind' => 'restore', 'backup_id' => $data['backup_id'], 'status' => 'pending', 'requested_by' => Actor::current(),
        ]);
        RunBackupTask::dispatch($run->id);

        Activity::log('backup.restore', "Asked to restore the backup {$data['backup_id']}", $application);

        return back()->with('status', "Restore of {$data['backup_id']} queued: a safety backup of the current state is taken first.");
    }

    public function destroy(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{backup_id: string, confirm_delete: string} $data */
        $data = $request->validate([
            'backup_id' => ['required', 'string', 'regex:/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$/'],
            'confirm_delete' => ['required', 'string'],
        ]);
        if ($data['confirm_delete'] !== $application->slug) {
            return back()->withErrors(['confirm_delete' => 'Type the website identifier exactly to delete the backup.']);
        }
        try {
            $agent->deleteBackup($application->slug, $data['backup_id'], $application->slug);
        } catch (AgentError $e) {
            return back()->withErrors(['backup' => ucfirst($e->getMessage())]);
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => $e->getMessage()]);
        }

        Activity::log('backup.delete', "Deleted the backup {$data['backup_id']}", $application);

        return back()->with('status', "Backup {$data['backup_id']} deleted.");
    }

    /**
     * Copy a local backup off the server now (one taken before the copies were on, or a retry).
     */
    public function uploadRemote(Request $request, Application $application, RemoteBackups $remote): RedirectResponse
    {
        $id = $this->backupId($request);
        if (! BackupStorage::current()->canUpload()) {
            return back()->withErrors(['backup' => 'Off-server copies are not set up (Settings → Backup storage).']);
        }
        try {
            $remote->uploadExisting($application, $id);
        } catch (RuntimeException $e) {
            return back()->withErrors(['backup' => "The off-server copy failed: {$e->getMessage()}"]);
        }

        return back()->with('status', "Backup {$id} is copied to R2, encrypted.");
    }

    /**
     * Download, decrypt and check a remote copy, without writing anything.
     */
    public function verifyRemote(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $id = $this->backupId($request);
        $storage = BackupStorage::current();
        if (! $storage->isConfigured() || ! $storage->hasKey()) {
            return back()->withErrors(['backup' => 'The off-server storage or the backup key is not set up.']);
        }
        try {
            $object = $agent->remoteVerify($storage->params(), (string) $storage->identity, $application->slug, $id);
        } catch (AgentException $e) {
            Activity::log('backup.remote', "The check of the off-server copy {$id} failed: ".RemoteBackups::safe($e), $application, 'failed');

            return back()->withErrors(['backup' => "The off-server copy of {$id} did not check: ".RemoteBackups::safe($e)]);
        }
        $storage->countRequests(0, 2);
        Activity::log('backup.remote', "Checked the off-server copy {$id}: downloaded, decrypted, every checksum matches", $application);

        return back()->with('status', "The off-server copy of {$id} is good: downloaded, decrypted and every checksum matches ("
            .RemoteBackups::size((int) $object['size_bytes']).'). Nothing was changed.');
    }

    /**
     * Bring a remote copy back to this server as a local backup (then restore it as usual).
     */
    public function fetchRemote(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $id = $this->backupId($request);
        $storage = BackupStorage::current();
        if (! $storage->isConfigured() || ! $storage->hasKey()) {
            return back()->withErrors(['backup' => 'The off-server storage or the backup key is not set up.']);
        }
        try {
            $agent->remoteFetch($storage->params(), (string) $storage->identity, $application->slug, $id);
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => "The off-server copy of {$id} could not be brought back: ".RemoteBackups::safe($e)]);
        }
        $storage->countRequests(0, 2);
        Activity::log('backup.remote', "Brought the off-server copy {$id} back to this server (checked)", $application);

        return back()->with('status', "Backup {$id} is back on this server, checked. Restore it from the list when you are ready: a safety backup is taken first.");
    }

    public function destroyRemote(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $id = $this->backupId($request);
        if ($request->input('confirm_delete') !== $application->slug) {
            return back()->withErrors(['confirm_delete' => 'Type the website identifier exactly to delete the off-server copy.']);
        }
        $storage = BackupStorage::current();
        if (! $storage->isConfigured()) {
            return back()->withErrors(['backup' => 'The off-server storage is not connected.']);
        }
        try {
            $agent->remoteDelete($storage->params(), $application->slug, $id);
        } catch (AgentException $e) {
            return back()->withErrors(['backup' => RemoteBackups::safe($e)]);
        }
        Activity::log('backup.remote', "Deleted the off-server copy {$id}", $application);

        return back()->with('status', "The off-server copy of {$id} is deleted.");
    }

    private function backupId(Request $request): string
    {
        /** @var array{backup_id: string} $data */
        $data = $request->validate(['backup_id' => ['required', 'string', 'regex:/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$/']]);

        return $data['backup_id'];
    }
}
