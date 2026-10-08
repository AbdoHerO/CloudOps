<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/hooks/{provider}/{slug}', WebhookController::class)
    ->where(['provider' => 'github|gitlab', 'slug' => '[a-z][a-z0-9-]{1,24}[a-z0-9]'])
    ->name('webhooks.receive');
