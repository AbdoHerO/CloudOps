<?php

declare(strict_types=1);

namespace App\Files;

use App\Models\Application;
use Illuminate\Validation\ValidationException;

/**
 * The parts of a website the File Manager shows, and light path checks. The agent checks every
 * path again inside the website's area (openat2 beneath it); these checks only give early,
 * friendly errors.
 */
final class Areas
{
    /** @var array<string, array{0: string, 1: string, 2: string}> name => [label, icon, description] */
    public const ALL = [
        'source' => ['Website files', 'folder', "The website's own files. A website uploaded as a ZIP is published from here."],
        'live' => ['Live version', 'rocket', 'What visitors see now. A change applies at once, but the next deployment replaces it.'],
        'storage' => ['Storage', 'hard-drive', 'Files kept across deployments: uploads and the application storage.'],
        'logs' => ['Logs', 'scroll-text', 'Deployment logs, read-only.'],
    ];

    public static function default(Application $application): string
    {
        return $application->current_release !== null && $application->repository_url !== '' ? 'live' : 'source';
    }

    public static function valid(?string $area): bool
    {
        return $area !== null && isset(self::ALL[$area]);
    }

    /**
     * A path relative to an area: "" for the area itself, no leading or trailing slash.
     */
    public static function path(?string $path, string $field = 'path'): string
    {
        $path = trim((string) $path, '/');
        if ($path === '' || $path === '.') {
            return '';
        }
        if (strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || ! mb_check_encoding($path, 'UTF-8')) {
            throw ValidationException::withMessages([$field => 'That path is not valid.']);
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strlen($part) > 255) {
                throw ValidationException::withMessages([$field => 'That path is not valid.']);
            }
        }

        return $path;
    }

    /**
     * One file or folder name.
     */
    public static function name(?string $name, string $field = 'name'): string
    {
        $name = trim((string) $name);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || strlen($name) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $name) === 1 || ! mb_check_encoding($name, 'UTF-8')) {
            throw ValidationException::withMessages([$field => 'Use a name without slashes or control characters (at most 255 bytes).']);
        }

        return $name;
    }

    public static function join(string $dir, string $name): string
    {
        return $dir === '' ? $name : $dir.'/'.$name;
    }

    public static function parent(string $path): string
    {
        $i = strrpos($path, '/');

        return $i === false ? '' : substr($path, 0, $i);
    }

    /**
     * Breadcrumbs of a path: [label, path] from the area down.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function crumbs(string $path): array
    {
        $out = [];
        $acc = '';
        foreach ($path === '' ? [] : explode('/', $path) as $part) {
            $acc = $acc === '' ? $part : $acc.'/'.$part;
            $out[] = [$part, $acc];
        }

        return $out;
    }

    /**
     * The editor language for a file name (CodeMirror mode names).
     */
    public static function language(string $name): string
    {
        $n = strtolower($name);
        $ext = str_contains($n, '.') ? substr($n, strrpos($n, '.') + 1) : $n;

        return match (true) {
            str_ends_with($n, '.blade.php'), in_array($ext, ['php', 'phtml'], true), $n === 'artisan' => 'php',
            in_array($ext, ['html', 'htm', 'vue', 'svelte', 'twig'], true) => 'html',
            in_array($ext, ['css', 'scss', 'sass', 'less'], true) => 'css',
            in_array($ext, ['js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'map'], true) => 'javascript',
            in_array($ext, ['json', 'lock'], true) => 'json',
            in_array($ext, ['yml', 'yaml', 'neon'], true) => 'yaml',
            in_array($ext, ['xml', 'svg'], true) => 'xml',
            in_array($ext, ['md', 'markdown'], true) => 'markdown',
            in_array($ext, ['sql'], true) => 'sql',
            default => 'text',
        };
    }
}
