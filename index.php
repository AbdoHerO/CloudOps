<?php

declare(strict_types=1);

// CloudOps fixture: a plain PHP site for the hosting tests (agent/test/integration-hosting.sh).
header('Content-Type: text/plain');
$uid = function_exists('posix_geteuid') ? posix_geteuid() : -1;
echo "php-site v1\n";
echo 'user='.($uid >= 0 ? (posix_getpwuid($uid)['name'] ?? '?') : '?')."\n";
