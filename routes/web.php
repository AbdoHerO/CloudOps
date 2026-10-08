<?php

use App\Jobs\FixtureJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// CloudOps deployment fixture marker
Route::get('/cloudops-fixture', fn () => response("fixture db\n", 200)->header('Content-Type', 'text/plain'));

// CloudOps database test: the connection the application really uses at request time.
Route::get('/cloudops-db', fn () => response()->json([
    'driver' => DB::connection()->getDriverName(),
    'database' => DB::connection()->getDatabaseName(),
    'items' => DB::table('fixture_items')->count(),
]));

// CloudOps queue test: dispatch a job (optionally a slow one) and list what the workers did.
Route::get('/cloudops-queue/{token}', function (string $token) {
    abort_unless(preg_match('/^[a-z0-9-]{8,64}$/', $token) === 1, 404);
    FixtureJob::dispatch($token, min((int) request('sleep', 0), 120));

    return response()->json(['queued' => $token]);
});
Route::get('/cloudops-jobs', fn () => response()->json(DB::table('fixture_jobs')->orderBy('id')->get()));
Route::get('/cloudops-ticks', fn () => response()->json(DB::table('fixture_ticks')->orderBy('id')->get()));
