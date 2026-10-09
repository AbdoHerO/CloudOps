<?php

declare(strict_types=1);

namespace App\Files;

use RuntimeException;
use ZipArchive;

/**
 * Looks inside an uploaded website ZIP before anything is created: what kind of website it is,
 * where its public files are and what it needs. It only reads the archive's directory and two
 * small text files (composer.json, .env.example); nothing is extracted here. The agent checks
 * every member again when it extracts (as the website's user, inside its folder).
 */
final class ZipInspector
{
    private const MAX_ENTRIES = 20000;

    private const MAX_BYTES = 2 * 1024 * 1024 * 1024;

    private const DOCROOT_NAMES = ['public', 'web', 'www', 'htdocs', 'html', 'public_html'];

    /**
     * @return array{type: string, document_root: string, root: string, php: string, framework: string, name: string,
     *               composer: bool, package_json: bool, env_example: bool, database: bool, exposed_secrets: list<string>,
     *               entries: int, bytes: int, notes: list<string>}
     */
    public static function inspect(string $path, string $fileName): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This file is not a ZIP archive (or it is damaged).');
        }
        try {
            $count = $zip->count();
            if ($count === 0) {
                throw new RuntimeException('The archive is empty.');
            }
            if ($count > self::MAX_ENTRIES) {
                throw new RuntimeException(sprintf('The archive holds %d entries: at most %d are allowed.', $count, self::MAX_ENTRIES));
            }
            $names = [];
            $bytes = 0;
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $name = str_replace('\\', '/', (string) $stat['name']);
                $parts = array_values(array_filter(explode('/', $name), fn (string $p): bool => $p !== '' && $p !== '.'));
                if (str_starts_with($name, '/') || in_array('..', $parts, true)) {
                    throw new RuntimeException('The archive is unsafe: "'.mb_substr($name, 0, 120).'" points outside its folder.');
                }
                if ($parts === [] || in_array('__MACOSX', $parts, true)) {
                    continue;
                }
                $bytes += (int) $stat['size'];
                $names[implode('/', $parts).(str_ends_with($name, '/') ? '/' : '')] = true;
            }
            if ($bytes > self::MAX_BYTES) {
                throw new RuntimeException('The archive expands to more than 2 GB.');
            }

            // One top folder (project-main/) holding everything: the website is inside it.
            $tops = [];
            foreach (array_keys($names) as $n) {
                $tops[explode('/', rtrim($n, '/'))[0]] = true;
            }
            $root = '';
            if (count($tops) === 1) {
                $top = (string) array_key_first($tops);
                $isDir = isset($names[$top.'/']) || count(array_filter(array_keys($names), fn (string $n): bool => str_starts_with($n, $top.'/'))) > 0;
                if ($isDir && ! in_array(strtolower($top), self::DOCROOT_NAMES, true)) {
                    $root = $top;
                }
            }
            $has = fn (string $rel): bool => isset($names[$root === '' ? $rel : $root.'/'.$rel]);
            $read = function (string $rel) use ($zip, $root): string {
                $content = $zip->getFromName($root === '' ? $rel : $root.'/'.$rel, 1024 * 1024);

                return is_string($content) ? $content : '';
            };

            $composer = $has('composer.json');
            $php = $framework = $name = '';
            if ($composer) {
                $json = json_decode($read('composer.json'), true);
                if (is_array($json)) {
                    $require = is_array($json['require'] ?? null) ? $json['require'] : [];
                    $php = is_string($require['php'] ?? null) ? mb_substr($require['php'], 0, 100) : '';
                    $framework = is_string($require['laravel/framework'] ?? null) ? mb_substr($require['laravel/framework'], 0, 100) : '';
                    $name = is_string($json['name'] ?? null) ? (string) last(explode('/', $json['name'])) : '';
                }
            }
            [$type, $docroot] = match (true) {
                $has('artisan') && $framework !== '' && $has('public/index.php') => ['laravel', 'public'],
                $has('public/index.php') => ['php', 'public'],
                $has('index.php') => ['php', '.'],
                $has('public/index.html') => ['static', 'public'],
                $has('index.html') => ['static', '.'],
                default => ['unknown', '.'],
            };
            $envExample = $has('.env.example');
            $database = $type === 'laravel' || ($envExample && preg_match('/^DB_CONNECTION=(mysql|mariadb)\s*$/m', $read('.env.example')) === 1);
            $notes = [];
            if ($has('artisan') && $type !== 'laravel') {
                $notes[] = 'artisan is present, but composer.json does not require laravel/framework or public/index.php is missing.';
            }
            if ($type === 'php' && $docroot === '.' && $composer) {
                $notes[] = 'The website is served from its top folder: composer.json and vendor/ are reachable unless it blocks them. A public/ folder is safer.';
            }
            if ($has('node_modules/')) {
                $notes[] = 'node_modules/ is included: it is rebuilt on the server anyway, a smaller ZIP without it uploads faster.';
            }
            $secrets = array_values(array_filter(['.env', 'auth.json'], $has));
            $fallback = (string) preg_replace('/\.zip$/i', '', basename($fileName));

            return [
                'type' => $type, 'document_root' => $docroot, 'root' => $root, 'php' => $php, 'framework' => $framework,
                'name' => $name !== '' ? $name : ($root !== '' ? $root : $fallback),
                'composer' => $composer, 'package_json' => $has('package.json'), 'env_example' => $envExample, 'database' => $database,
                'exposed_secrets' => $secrets, 'entries' => count($names), 'bytes' => $bytes, 'notes' => $notes,
            ];
        } finally {
            $zip->close();
        }
    }
}
