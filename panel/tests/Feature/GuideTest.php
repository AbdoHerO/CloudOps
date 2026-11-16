<?php

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

/*
 * The video guide: a page for everyone signed in, linked at the bottom of the sidebar, whose files
 * (outside the repository) are served from config('cloudops.guide.dir').
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = storage_path('framework/testing/guide-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->dir);
    config(['cloudops.guide.dir' => $this->dir]);
    $this->viewer = User::factory()->create(['name' => 'Viewer', 'is_admin' => false]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function installGuide(string $dir): void
{
    file_put_contents("{$dir}/guide.mp4", str_repeat("\x00\x01\x02\x03", 1024));
    file_put_contents("{$dir}/guide.vtt", "WEBVTT\n\n00:00:00.900 --> 00:00:02.500\nBienvenue dans CloudOps,\n");
    file_put_contents("{$dir}/chapters.json", json_encode([['start' => 0, 'title' => 'Introduction'], ['start' => 45.4, 'title' => '02 · Publier un site depuis Git'], ['nope' => 1]]));
}

it('keeps the guide for signed-in people', function () {
    foreach (['/guide', '/guide/video', '/guide/captions', '/guide/poster'] as $url) {
        $this->get($url)->assertRedirect('/login');
    }
});

it('links the guide at the bottom of the sidebar, for every role', function () {
    $this->actingAs($this->viewer)->get('/guide')
        ->assertOk()
        ->assertSeeInOrder(['<div class="sidebar-foot">', 'href="'.route('guide.show').'"', 'aria-current="page"', 'Video guide', 'Sign out'], false);
});

it('says so when the video is not on the server', function () {
    $this->actingAs($this->viewer)->get('/guide')->assertOk()->assertSee('The video guide is not on this server yet')->assertDontSee('<video', false);
    $this->get('/guide/video')->assertNotFound();
    $this->get('/guide/captions')->assertNotFound();
});

it('shows the player, its French subtitles and the chapters', function () {
    installGuide($this->dir);
    $this->actingAs($this->viewer)->get('/guide')
        ->assertOk()
        ->assertSee('src="'.route('guide.video').'"', false)
        ->assertSee('srclang="fr"', false)
        ->assertSee('data-guide-seek="45.4"', false)
        ->assertSee('0:45')
        ->assertSee('02 · Publier un site depuis Git')
        ->assertDontSee('poster=', false);
});

it('serves the video with byte ranges, so the player can seek', function () {
    installGuide($this->dir);
    $this->actingAs($this->viewer);
    $full = $this->get('/guide/video');
    $full->assertOk();
    expect($full->headers->get('Content-Type'))->toBe('video/mp4')
        ->and($full->headers->get('Accept-Ranges'))->toBe('bytes');
    $part = $this->get('/guide/video', ['Range' => 'bytes=100-199']);
    $part->assertStatus(206);
    expect($part->headers->get('Content-Range'))->toBe('bytes 100-199/4096')
        ->and($part->headers->get('Content-Length'))->toBe('100');
});

it('serves the subtitles as WebVTT', function () {
    installGuide($this->dir);
    $response = $this->actingAs($this->viewer)->get('/guide/captions');
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('text/vtt');
});

it('lets the page play media from the panel only', function () {
    expect(SecurityHeaders::CSP)->toContain("media-src 'self'")
        ->and(SecurityHeaders::CSP)->toContain("default-src 'none'");
});
