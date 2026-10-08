<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\RunBackupTask;
use App\Models\Application;
use App\Support\Actor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Back up now and restore. Both are queued: a large database takes longer than a web request.
 */
final class BackupController
{
    public function store(Application $application): RedirectResponse
    {
        $run = $application->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => Actor::current()]);
        RunBackupTask::dispatch($run->id);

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

        return back()->with('status', "Restore of {$data['backup_id']} queued.");
    }
}
