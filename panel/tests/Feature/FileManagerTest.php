<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Files\Areas;
use App\Files\Transfers;
use App\Models\Application;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * Plays the agent for the File Manager: answers from a script, records every call, reads what
 * the panel put in the transfer folder (write, upload) and creates downloads there.
 */
final class FileAgent extends Agent
{
    /** @var list<array{op: string, params: array<string, mixed>, transfer?: string}> */
    public array $calls = [];

    /** @var array<string, list<array<string, mixed>|Throwable>> */
    public array $answers = [];

    public function __construct(private readonly string $dir) {}

    public function answer(string $op, array|Throwable $a): self
    {
        $this->answers[$op][] = $a;

        return $this;
    }

    protected function run(string $operation, array $params = []): array
    {
        $call = ['op' => $operation, 'params' => $params];
        $file = isset($params['transfer']) ? $this->dir.'/'.$params['transfer'] : null;
        if ($file !== null && in_array($operation, ['filesystem.write', 'filesystem.upload'], true)) {
            $call['transfer'] = (string) file_get_contents($file);
        }
        $this->calls[] = $call;
        $next = array_shift($this->answers[$operation]) ?? throw new RuntimeException("no scripted answer for {$operation}");
        if ($next instanceof Throwable) {
            throw $next;
        }
        if ($operation === 'filesystem.download' && $file !== null) {
            file_put_contents($file, 'downloaded bytes');
        }

        return $next;
    }
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cloudops-transfer-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir]);
    $this->agent = new FileAgent($this->dir);
    app()->instance(Agent::class, $this->agent);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'name' => 'Shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => '',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created',
    ]);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

function entryOf(string $name, string $type = 'file', array $extra = []): array
{
    return $extra + ['name' => $name, 'type' => $type, 'size' => 1234, 'modified' => '2026-10-09T08:00:00Z', 'mode' => '0640'];
}

it('lists a folder with protected files marked and breadcrumbs', function () {
    $this->agent->answer('filesystem.list', ['area' => 'source', 'path' => 'app', 'exists' => true, 'total' => 3, 'truncated' => false, 'offset' => 0, 'limit' => 200,
        'entries' => [entryOf('Http', 'dir'), entryOf('.env', 'file', ['protected' => true]), entryOf('helpers.php', 'file', ['editable' => true])]]);
    $this->get('/applications/shop/files?area=source&path=app')->assertOk()
        ->assertSee('Website files')->assertSee('helpers.php')->assertSee('Manage on Environment')->assertSee('Up one folder')
        ->assertSee('/applications/shop/files/edit?area=source&amp;path=app%2Fhelpers.php', false);
    expect($this->agent->calls[0])->toBe(['op' => 'filesystem.list', 'params' => ['slug' => 'shop', 'area' => 'source', 'path' => 'app', 'offset' => 0, 'limit' => 200, 'sort' => 'name']]);
});

it('opens on the source area for an uploaded website and shows a first-upload state', function () {
    $this->agent->answer('filesystem.list', ['area' => 'source', 'path' => '', 'exists' => false, 'entries' => [], 'total' => 0, 'truncated' => false]);
    $this->get('/applications/shop/files')->assertOk()->assertSee('No website files yet')->assertSee('Upload files');
});

it('warns that the live version is replaced at the next deployment, and keeps logs read-only', function () {
    $this->agent->answer('filesystem.list', ['area' => 'live', 'path' => '', 'exists' => true, 'entries' => [], 'total' => 0, 'truncated' => false])
        ->answer('filesystem.list', ['area' => 'logs', 'path' => '', 'exists' => true, 'entries' => [entryOf('deploy-1.log')], 'total' => 1, 'truncated' => false, 'read_only' => true]);
    $this->get('/applications/shop/files?area=live')->assertOk()->assertSee('the next deployment replaces it');
    $this->get('/applications/shop/files?area=logs')->assertOk()->assertSee('read-only')->assertDontSee('Upload files')->assertDontSee('data-dialog-open="#dlg-folder"', false);
});

it('searches names and shows agent refusals plainly', function () {
    $this->agent->answer('filesystem.search', ['query' => 'kernel', 'path' => '', 'truncated' => false, 'results' => [entryOf('Kernel.php', 'file', ['path' => 'app/Http/Kernel.php', 'editable' => true])]])
        ->answer('filesystem.list', new AgentError('denied_resource', 'evil is or goes through a symbolic link or another disk: the File Manager does not follow those'));
    $this->get('/applications/shop/files?area=source&q=kernel')->assertOk()->assertSee('1 result(s)')->assertSee('Kernel.php')->assertSee('/app/Http');
    $this->get('/applications/shop/files?area=source&path=evil')->assertOk()->assertSee('This folder cannot be shown')->assertSee('does not follow those');
});

it('opens a text file in the editor and saves it only if unchanged since', function () {
    $sha = str_repeat('a', 64);
    $this->agent->answer('filesystem.read', ['path' => 'index.php', 'size' => 13, 'modified' => '2026-10-09T08:00:00Z', 'sha256' => $sha, 'content' => '<?php echo 1;'])
        ->answer('filesystem.write', ['path' => 'index.php', 'size' => 14, 'sha256' => str_repeat('b', 64), 'replaced' => true])
        ->answer('filesystem.write', new AgentError('conflict', 'index.php changed since it was opened (a deployment or another window): reload it before saving'));
    $this->get('/applications/shop/files/edit?area=source&path=index.php')->assertOk()->assertSee('&lt;?php echo 1;', false)->assertSee('data-language="php"', false);

    $this->putJson('/applications/shop/files/content', ['area' => 'source', 'path' => 'index.php', 'content' => "<?php echo 2;\r\n", 'sha256' => $sha])
        ->assertOk()->assertJson(['sha256' => str_repeat('b', 64)]);
    $write = $this->agent->calls[1];
    expect($write['params']['expected_sha256'])->toBe($sha)->and($write['transfer'])->toBe("<?php echo 2;\n")
        ->and(glob($this->dir.'/*'))->toBe([]); // the transfer file is removed after the save

    $this->putJson('/applications/shop/files/content', ['area' => 'source', 'path' => 'index.php', 'content' => 'x', 'sha256' => $sha])
        ->assertStatus(409)->assertJson(['message' => 'Index.php changed since it was opened (a deployment or another window): reload it before saving']);
});

it('downloads as an attachment that is never rendered by the panel', function () {
    $this->agent->answer('filesystem.stat', entryOf('site', 'dir'))->answer('filesystem.download', ['transfer' => 'x', 'size' => 16]);
    $response = $this->get('/applications/shop/files/download?area=source&path=site');
    $response->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('site.zip');
});

it('creates folders and files, renames and moves through the agent', function () {
    $this->agent->answer('filesystem.mkdir', ['path' => 'public/images'])
        ->answer('filesystem.write', ['path' => 'about.html', 'size' => 0, 'sha256' => str_repeat('e', 64), 'replaced' => false])
        ->answer('filesystem.rename', ['path' => 'about-us.html'])
        ->answer('filesystem.move', ['moved' => ['public/about-us.html']]);
    $this->post('/applications/shop/files/folder', ['area' => 'source', 'dir' => 'public', 'name' => 'images'])->assertSessionHas('status', 'Folder images created.');
    $this->post('/applications/shop/files/file', ['area' => 'source', 'dir' => '', 'name' => 'about.html'])->assertRedirect('/applications/shop/files/edit?area=source&path=about.html');
    $this->post('/applications/shop/files/rename', ['area' => 'source', 'path' => 'about.html', 'name' => 'about-us.html'])->assertSessionHas('status');
    $this->post('/applications/shop/files/move', ['area' => 'source', 'paths' => ['about-us.html'], 'to' => 'public'])->assertSessionHas('status', '1 item(s) moved.');
    expect(array_column($this->agent->calls, 'op'))->toBe(['filesystem.mkdir', 'filesystem.write', 'filesystem.rename', 'filesystem.move'])
        ->and($this->agent->calls[0]['params']['path'])->toBe('public/images')
        ->and($this->agent->calls[1]['transfer'])->toBe('')
        ->and($this->agent->calls[3]['params'])->toBe(['slug' => 'shop', 'area' => 'source', 'paths' => ['about-us.html'], 'to' => 'public']);
});

it('refuses unsafe paths and names before anything reaches the agent', function () {
    foreach ([
        ['/applications/shop/files/folder', ['area' => 'source', 'dir' => '../..', 'name' => 'x']],
        ['/applications/shop/files/folder', ['area' => 'source', 'dir' => '', 'name' => 'a/b']],
        ['/applications/shop/files/rename', ['area' => 'source', 'path' => 'a/../../etc', 'name' => 'x']],
        ['/applications/shop/files/move', ['area' => 'source', 'paths' => ["a\0b"], 'to' => '']],
    ] as [$url, $data]) {
        $this->post($url, $data)->assertSessionHasErrors();
    }
    $this->post('/applications/shop/files/folder', ['area' => 'etc', 'name' => 'x'])->assertNotFound();
    expect($this->agent->calls)->toBe([]);
});

it('runs delete, copy, archive and extract as hosting jobs', function () {
    $this->agent->answer('filesystem.delete', ['deleted' => ['old']])
        ->answer('filesystem.copy', ['copied' => ['public/a (copy).css'], 'skipped' => 0])
        ->answer('filesystem.archive', ['path' => 'backup.zip', 'size' => 2048, 'entries' => 3, 'skipped' => 1])
        ->answer('filesystem.extract', ['to' => 'site', 'files' => 12, 'folders' => 3, 'bytes' => 4096, 'skipped' => ['site/.env (protected: .env)']]);
    $this->post('/applications/shop/files/delete', ['area' => 'source', 'dir' => '', 'paths' => ['old']])->assertRedirect();
    $this->post('/applications/shop/files/copy', ['area' => 'source', 'dir' => 'public', 'paths' => ['public/a.css'], 'to' => 'public'])->assertRedirect();
    $this->post('/applications/shop/files/archive', ['area' => 'source', 'dir' => '', 'paths' => ['app', 'index.php'], 'name' => 'backup'])->assertRedirect();
    $this->post('/applications/shop/files/extract', ['area' => 'source', 'dir' => '', 'path' => 'site.zip', 'to' => 'site', 'strip_root' => '1'])->assertRedirect();

    $jobs = HostingJob::query()->orderBy('id')->get();
    expect($jobs->pluck('type')->all())->toBe(['file.delete', 'file.copy', 'file.archive', 'file.extract'])
        ->and($jobs->pluck('status')->unique()->all())->toBe(['successful'])
        ->and($jobs[2]->params['to'])->toBe('backup.zip')
        ->and($jobs[3]->stage)->toBe('12 file(s) extracted into /site; 1 left out (protected files, links).')
        ->and($this->agent->calls[3]['params'])->toBe(['slug' => 'shop', 'area' => 'source', 'path' => 'site.zip', 'to' => 'site', 'overwrite' => false, 'strip_root' => true, 'parents' => true]);
    $this->get("/jobs/{$jobs[3]->id}")->assertOk()->assertSee('Back to the files');
});

it('uploads in chunks through the transfer folder and hands the file to the agent', function () {
    $start = $this->postJson('/applications/shop/files/uploads', ['area' => 'source', 'dir' => 'public', 'name' => 'css/site.css', 'size' => 10])->assertOk();
    $id = $start->json('upload');
    expect($id)->toMatch('/^[a-f0-9]{32}$/');

    $chunk = fn (int $offset, string $body) => $this->call('POST', "/applications/shop/files/uploads/{$id}?offset={$offset}", [], [], [],
        ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $body);
    $chunk(0, 'body{')->assertOk()->assertJson(['received' => 5]);
    $chunk(0, 'body{')->assertStatus(409); // out of order: refused, nothing appended
    $chunk(5, 'a:b}')->assertOk()->assertJson(['received' => 9]);
    $this->postJson("/applications/shop/files/uploads/{$id}/finish")->assertStatus(409); // 9 of 10 bytes
    $chunk(9, "\nEXTRA")->assertStatus(409)->assertJson(['received' => 9]); // more than announced: refused, nothing kept
    $chunk(9, "\n")->assertOk()->assertJson(['received' => 10]);

    $this->agent->answer('filesystem.upload', ['path' => 'public/css/site.css', 'size' => 10, 'sha256' => str_repeat('c', 64), 'replaced' => false]);
    $this->postJson("/applications/shop/files/uploads/{$id}/finish")->assertOk()->assertJson(['path' => 'public/css/site.css']);
    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop', 'area' => 'source', 'path' => 'public/css/site.css', 'transfer' => $id, 'overwrite' => false, 'parents' => true])
        ->and($this->agent->calls[0]['transfer'])->toBe("body{a:b}\n")
        ->and(glob($this->dir.'/*'))->toBe([]);
});

it('keeps uploads to the person and website that started them, within the size limit', function () {
    config(['cloudops.files.max_upload_bytes' => 100]);
    $this->postJson('/applications/shop/files/uploads', ['area' => 'source', 'name' => 'big.zip', 'size' => 101])->assertStatus(422);
    $id = $this->postJson('/applications/shop/files/uploads', ['area' => 'source', 'name' => 'a.txt', 'size' => 1])->json('upload');
    $other = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'blog', 'type' => 'php', 'php_version' => '8.3', 'repository_url' => '', 'repository_branch' => 'main',
        'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created',
    ]);
    $this->postJson("/applications/{$other->slug}/files/uploads/{$id}/finish")->assertNotFound();
    $this->actingAs(User::factory()->create());
    $this->postJson("/applications/shop/files/uploads/{$id}/finish")->assertNotFound();
    $this->postJson('/applications/shop/files/uploads/../../etc/finish')->assertNotFound();
});

it('accepts a plain form upload without JavaScript', function () {
    $this->agent->answer('filesystem.upload', ['path' => 'logo.png', 'size' => 3, 'sha256' => str_repeat('d', 64), 'replaced' => false]);
    $this->post('/applications/shop/files/upload', ['area' => 'source', 'dir' => '', 'files' => [UploadedFile::fake()->createWithContent('logo.png', 'PNG')]])
        ->assertSessionHas('status', '1 file(s) uploaded.');
    expect($this->agent->calls[0]['transfer'])->toBe('PNG');
});

it('validates paths and names like the agent does', function () {
    expect(Areas::path('a/b/c.php'))->toBe('a/b/c.php')->and(Areas::path('/a/b/'))->toBe('a/b')->and(Areas::path(''))->toBe('')
        ->and(Areas::crumbs('a/b'))->toBe([['a', 'a'], ['b', 'a/b']])->and(Areas::language('resources/views/x.blade.php'))->toBe('php')
        ->and(Areas::language('app.ts'))->toBe('javascript')->and(Areas::language('photo.jpg'))->toBe('text');
    foreach (['../x', 'a/../b', "a\nb", 'a//b'] as $bad) {
        expect(fn () => Areas::path($bad))->toThrow(ValidationException::class);
    }
    expect(fn () => Areas::name('a/b'))->toThrow(ValidationException::class);
});

it('cleans abandoned transfer files only', function () {
    $t = new Transfers($this->dir);
    $old = $t->put('old');
    $new = $t->put('new');
    touch($this->dir.'/'.$old, time() - 8 * 3600);
    file_put_contents($this->dir.'/keep.txt', 'not a transfer');
    touch($this->dir.'/keep.txt', time() - 8 * 3600);
    $this->artisan('cloudops:files-clean')->assertSuccessful();
    expect(file_exists($this->dir.'/'.$old))->toBeFalse()->and(file_exists($this->dir.'/'.$new))->toBeTrue()->and(file_exists($this->dir.'/keep.txt'))->toBeTrue();
    @unlink($this->dir.'/keep.txt');
});
