<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The panel's own schedule, run every minute by cloudops-panel-scheduler.timer (as cloudops).
 */
Schedule::command('cloudops:monitor')->everyFiveMinutes()->withoutOverlapping();

// Local backups of every application; the queue worker runs them one at a time.
Schedule::command('cloudops:backup --all')->dailyAt('03:30')->withoutOverlapping();
