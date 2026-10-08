<?php

// CloudOps fixture: a deliberately broken release that passes the pre-switch check (a direct
// FastCGI request from the agent) but fails behind Nginx, so the post-switch check must fail and
// the deployment must be rolled back automatically.
if (($_SERVER['SERVER_SOFTWARE'] ?? '') !== 'cloudops-agent' && parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) === '/up') {
    http_response_code(500);
    echo "CloudOps fixture: broken behind Nginx
";
    exit;
}

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
