<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// CloudOps deployment fixture marker
Route::get('/cloudops-fixture', fn () => response("fixture v2
", 200)->header('Content-Type', 'text/plain'));
