<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Jobs\RunBackupTask;
use App\Models\Application;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

        return view('applications.backups', [
            'application' => $application, 'tab' => 'backups',
            'backups' => $list['backups'] ?? null,
            'destination' => $list['destination'] ?? ['kind' => 'local', 'off_server' => false],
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
}
