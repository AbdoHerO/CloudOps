<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The video guide, for everyone signed in: how to publish and run websites by hand, and how to hand
 * the work to an AI agent through MCP. The files live outside the repository, in
 * config('cloudops.guide.dir'): guide.mp4, guide.vtt, chapters.json, poster.jpg. The video is served
 * with byte ranges, so the player can seek without downloading it all.
 */
final class GuideController extends Controller
{
    /** @var array<string, array{string, string}> what => [file, content type] */
    private const FILES = [
        'video' => ['guide.mp4', 'video/mp4'],
        'captions' => ['guide.vtt', 'text/vtt; charset=UTF-8'],
        'poster' => ['poster.jpg', 'image/jpeg'],
    ];

    public function show(): View
    {
        return view('guide.show', [
            'available' => is_file(self::path('video')),
            'captions' => is_file(self::path('captions')),
            'poster' => is_file(self::path('poster')),
            'chapters' => self::chapters(),
        ]);
    }

    public function video(): BinaryFileResponse
    {
        return self::serve('video');
    }

    public function captions(): BinaryFileResponse
    {
        return self::serve('captions');
    }

    public function poster(): BinaryFileResponse
    {
        return self::serve('poster');
    }

    private static function serve(string $what): BinaryFileResponse
    {
        $path = self::path($what);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => self::FILES[$what][1]]);
    }

    private static function path(string $what): string
    {
        return rtrim((string) config('cloudops.guide.dir'), '/\\').DIRECTORY_SEPARATOR.self::FILES[$what][0];
    }

    /**
     * chapters.json: [{"start": seconds, "title": "..."}], in order. Anything else is ignored.
     *
     * @return list<array{start: float, title: string, time: string}>
     */
    private static function chapters(): array
    {
        $file = rtrim((string) config('cloudops.guide.dir'), '/\\').DIRECTORY_SEPARATOR.'chapters.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $chapters = [];
        foreach (is_array($data) ? $data : [] as $c) {
            if (is_array($c) && is_numeric($c['start'] ?? null) && is_string($c['title'] ?? null) && $c['title'] !== '') {
                $start = max(0.0, (float) $c['start']);
                $chapters[] = ['start' => $start, 'title' => mb_substr($c['title'], 0, 120), 'time' => sprintf('%d:%02d', intdiv((int) $start, 60), (int) $start % 60)];
            }
        }

        return array_slice($chapters, 0, 40);
    }
}
