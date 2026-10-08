<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CloudOps scheduler test: one row a minute, recording the user and the release that ran it.
Artisan::command('fixture:tick', function () {
    $uid = posix_geteuid();
    DB::table('fixture_ticks')->insert(['uid' => $uid, 'user' => posix_getpwuid($uid)['name'] ?? '?', 'release' => basename(base_path())]);
})->purpose('CloudOps fixture: record a scheduler run');

Schedule::command('fixture:tick')->everyMinute();
