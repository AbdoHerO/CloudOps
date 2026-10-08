<?php

/*
 * The panel is unprivileged: every privileged action goes through the agent. It must never run a
 * command itself.
 */
arch('the panel never executes commands')
    ->expect('App')
    ->not->toUse(['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec']);

arch('no debugging leftovers')
    ->expect('App')
    ->not->toUse(['dd', 'dump', 'var_dump']);

it('contains no backtick shell operator', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
    $offenders = [];
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            if ($token === chr(96)) {
                $offenders[] = $file->getPathname();
                break;
            }
        }
    }
    expect($offenders)->toBe([]);
});
