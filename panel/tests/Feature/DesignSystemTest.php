<?php

use Symfony\Component\Finder\Finder;

/**
 * The views follow the panel's Content-Security-Policy (no inline style, script or event
 * handler: behaviour lives in resources/js/app.js) and every icon they name exists.
 *
 * @return array<string, string>
 */
function bladeViews(): array
{
    $views = [];
    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
        $views[$file->getRelativePathname()] = $file->getContents();
    }

    return $views;
}

it('has no inline style, script or event handler in any view', function () {
    foreach (bladeViews() as $name => $content) {
        expect(preg_match('/\sstyle\s*=/i', $content))->toBe(0, "{$name} has an inline style")
            ->and(preg_match('/<script(?![^>]*\ssrc=)/i', $content))->toBe(0, "{$name} has an inline script")
            ->and(preg_match('/\son[a-z]+\s*=\s*["\']/i', $content))->toBe(0, "{$name} has an inline event handler");
    }
});

it('names only icons that exist', function () {
    $names = [];
    foreach (bladeViews() as $name => $content) {
        preg_match_all('/<x-icon\s+name="([a-z0-9-]+)"/', $content, $m);
        preg_match_all('/<x-(?:empty|icon)\b[^>]*\s:?(?:icon|name)="[^"]*\'([a-z0-9-]+)\'/', $content, $quoted);
        preg_match_all('/<x-empty\s+icon="([a-z0-9-]+)"/', $content, $empty);
        preg_match_all('/\[\'[^\']+\', \'([a-z0-9-]+)\', (?:route|\$)/', $content, $arrays);
        foreach ([...$m[1], ...$quoted[1], ...$empty[1], ...$arrays[1]] as $icon) {
            $names[$icon][] = $name;
        }
    }
    expect(count($names))->toBeGreaterThan(30);
    foreach ($names as $icon => $where) {
        expect(is_file(resource_path("icons/{$icon}.svg")))->toBeTrue("icon {$icon} (".implode(', ', array_unique($where)).') is missing');
    }
});

it('serves the built assets with a policy that allows no inline code', function () {
    $this->get('/login')->assertOk()
        ->assertHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; media-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
});
