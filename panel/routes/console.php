<?php

use App\Models\ActivityEntry;
use Illuminate\Support\Facades\Schedule;

/*
 * The panel's own schedule, run every minute by cloudops-panel-scheduler.timer (as cloudops).
 */
Schedule::command('cloudops:monitor')->everyFiveMinutes()->withoutOverlapping();

// Hostname conflicts and the CloudOps Nginx include (read-only).
Schedule::command('cloudops:scan')->hourly()->withoutOverlapping();

// Local backups of every application; the queue worker runs them one at a time.
Schedule::command('cloudops:backup --all')->dailyAt('03:30')->withoutOverlapping();

// Abandoned File Manager uploads and downloads never fetched.
Schedule::command('cloudops:files-clean')->hourly()->withoutOverlapping();

// The audit log keeps a year of history.
Schedule::command('model:prune', ['--model' => [ActivityEntry::class]])->daily();
