<?php

declare(strict_types=1);

// CloudOps fixture: tries to read another application's secrets and code; every attempt must fail.
header('Content-Type: text/plain');
$targets = [
    'env' => '/srv/cloudops/apps/h-laravel/shared/.env',
    'code' => '/srv/cloudops/apps/h-laravel/current/artisan',
    'agent' => '/etc/cloudops/agent.json',
];
foreach ($targets as $name => $path) {
    $data = @file_get_contents($path);
    echo $name.'='.($data === false ? 'denied' : 'READABLE')."\n";
}
