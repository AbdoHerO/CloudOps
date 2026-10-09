<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Files\Areas;
use App\Files\Transfers;
use App\Http\Controllers\Concerns\ReceivesChunks;
use App\Jobs\Hosting\HostingJobs;
use App\Models\Application;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The File Manager of one website. Every operation goes to the agent, which runs it as the
 * website's own Linux user inside one area of the website (source, live, storage, logs). Large
 * data passes through the transfer folder; long operations (copy, delete, archive, extract) run
 * as hosting jobs.
 */
final class FileController
{
    use ReceivesChunks;

    public function __construct(private readonly Agent $agent, private readonly Transfers $transfers) {}

    public function index(Request $request, Application $application): View
    {
        $area = Areas::valid($request->query('area')) ? (string) $request->query('area') : Areas::default($application);
        $path = Areas::path((string) $request->query('path', ''));
        $query = trim((string) $request->query('q', ''));
        $sort = in_array($request->query('sort'), ['name', 'size', 'modified'], true) ? (string) $request->query('sort') : 'name';
        $page = max(1, (int) $request->query('page', 1));
        $listing = null;
        $results = null;
        $error = null;
        try {
            if ($query !== '') {
                $results = $this->agent->files('search', $application->slug, $area, ['path' => $path, 'query' => mb_substr($query, 0, 100)]);
            } else {
                $listing = $this->agent->files('list', $application->slug, $area, ['path' => $path, 'offset' => ($page - 1) * 200, 'limit' => 200, 'sort' => $sort]);
            }
        } catch (AgentError $e) {
            $error = $e->getMessage();
        } catch (AgentException $e) {
            $error = 'The server agent did not answer: '.$e->getMessage();
        }

        return view('files.index', [
            'application' => $application, 'tab' => 'files', 'area' => $area, 'path' => $path, 'query' => $query, 'sort' => $sort,
            'page' => $page, 'listing' => $listing, 'results' => $results, 'error' => $error,
            'chunkBytes' => (int) config('cloudops.files.chunk_bytes'), 'maxUpload' => (int) config('cloudops.files.max_upload_bytes'),
        ]);
    }

    public function edit(Request $request, Application $application): View|RedirectResponse
    {
        [$area, $path] = $this->target($request);
        try {
            $file = $this->agent->files('read', $application->slug, $area, ['path' => $path]);
        } catch (AgentException $e) {
            return $this->back($application, $area, Areas::parent($path))->withErrors(['files' => $this->message($e)]);
        }

        return view('files.edit', ['application' => $application, 'tab' => 'files', 'area' => $area, 'path' => $path, 'file' => $file,
            'language' => Areas::language(basename($path))]);
    }

    /**
     * Save from the editor. Refused when the file changed since it was opened (its SHA-256).
     */
    public function save(Request $request, Application $application): JsonResponse|RedirectResponse
    {
        [$area, $path] = $this->target($request);
        $data = $request->validate([
            'content' => ['present', 'nullable', 'string', 'max:'.(int) config('cloudops.files.editor_bytes')],
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $id = $this->transfers->put(str_replace("\r\n", "\n", (string) ($data['content'] ?? '')));
        try {
            $written = $this->agent->files('write', $application->slug, $area, ['path' => $path, 'transfer' => $id, 'expected_sha256' => $data['sha256']]);
        } catch (AgentException $e) {
            $status = $e instanceof AgentError && $e->errorCode === 'conflict' ? 409 : 422;

            return $request->wantsJson()
                ? response()->json(['message' => $this->message($e)], $status)
                : back()->withInput()->withErrors(['content' => $this->message($e)]);
        } finally {
            $this->transfers->delete($id);
        }

        Activity::log('files.edit', "Edited {$path} (".Areas::ALL[$area][0].')', $application);

        return $request->wantsJson()
            ? response()->json(['sha256' => $written['sha256'], 'size' => $written['size'], 'message' => 'Saved.'])
            : redirect()->route('files.edit', ['application' => $application, 'area' => $area, 'path' => $path])->with('status', 'Saved.');
    }

    /**
     * A file, or a folder as a ZIP, always as an attachment (never rendered on the panel's origin).
     */
    public function download(Request $request, Application $application): BinaryFileResponse|RedirectResponse
    {
        $area = $this->area($request);
        $path = Areas::path((string) $request->query('path', ''));
        $id = Transfers::newId();
        $this->transfers->path($id); // the transfer folder exists before the agent writes into it
        try {
            $stat = $this->agent->files('stat', $application->slug, $area, ['path' => $path]);
            $this->agent->files('download', $application->slug, $area, ['path' => $path, 'transfer' => $id]);
        } catch (AgentException $e) {
            $this->transfers->delete($id);

            return $this->back($application, $area, Areas::parent($path))->withErrors(['files' => $this->message($e)]);
        }
        Activity::log('files.download', 'Downloaded '.($path === '' ? 'all of ' : '').($path === '' ? Areas::ALL[$area][0] : $path), $application);
        $name = $path === '' ? $application->slug.'-'.$area : basename($path);
        if (($stat['type'] ?? '') === 'dir') {
            $name .= '.zip';
        }

        return response()->download($this->transfers->path($id), $name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    public function mkdir(Request $request, Application $application): RedirectResponse
    {
        $area = $this->area($request);
        $dir = Areas::path((string) $request->input('dir', ''), 'dir');
        $name = Areas::name((string) $request->input('name'));

        return $this->attempt($application, $area, $dir, fn () => $this->agent->files('mkdir', $application->slug, $area, ['path' => Areas::join($dir, $name)]), "Folder {$name} created.",
            ['files.mkdir', 'Created the folder '.Areas::join($dir, $name)]);
    }

    public function createFile(Request $request, Application $application): RedirectResponse
    {
        $area = $this->area($request);
        $dir = Areas::path((string) $request->input('dir', ''), 'dir');
        $name = Areas::name((string) $request->input('name'));
        $id = $this->transfers->put('');
        try {
            $this->agent->files('write', $application->slug, $area, ['path' => Areas::join($dir, $name), 'transfer' => $id]);
        } catch (AgentException $e) {
            return $this->back($application, $area, $dir)->withErrors(['files' => $this->message($e)]);
        } finally {
            $this->transfers->delete($id);
        }

        Activity::log('files.create', 'Created the file '.Areas::join($dir, $name), $application);

        return redirect()->route('files.edit', ['application' => $application, 'area' => $area, 'path' => Areas::join($dir, $name)])->with('status', "{$name} created.");
    }

    public function rename(Request $request, Application $application): RedirectResponse
    {
        [$area, $path] = $this->target($request);
        $name = Areas::name((string) $request->input('name'));

        return $this->attempt($application, $area, Areas::parent($path), fn () => $this->agent->files('rename', $application->slug, $area, ['path' => $path, 'name' => $name]), "Renamed to {$name}.",
            ['files.rename', "Renamed {$path} to {$name}"]);
    }

    public function move(Request $request, Application $application): RedirectResponse
    {
        $area = $this->area($request);
        $paths = $this->selection($request);
        $to = Areas::path((string) $request->input('to', ''), 'to');

        return $this->attempt($application, $area, $to, fn () => $this->agent->files('move', $application->slug, $area, ['paths' => $paths, 'to' => $to]), count($paths).' item(s) moved.',
            ['files.move', 'Moved '.implode(', ', array_slice($paths, 0, 5)).(count($paths) > 5 ? ' and '.(count($paths) - 5).' more' : '')." to /{$to}"]);
    }

    /**
     * Copy, delete, archive and extract may touch thousands of files: they run as jobs.
     */
    public function job(Request $request, Application $application, HostingJobs $jobs, string $operation): RedirectResponse
    {
        $area = $this->area($request);
        $dir = Areas::path((string) $request->input('dir', ''), 'dir');
        $params = ['area' => $area, 'dir' => $dir];
        switch ($operation) {
            case 'copy':
                $params += ['paths' => $this->selection($request), 'to' => Areas::path((string) $request->input('to', ''), 'to')];
                $resource = count($params['paths']).' item(s) to /'.$params['to'];
                break;
            case 'delete':
                $params += ['paths' => $this->selection($request)];
                $resource = count($params['paths']) === 1 ? $params['paths'][0] : count($params['paths']).' items in /'.$dir;
                break;
            case 'archive':
                $name = Areas::name((string) $request->input('name'));
                $name = str_ends_with(strtolower($name), '.zip') ? $name : $name.'.zip';
                $params += ['paths' => $this->selection($request), 'to' => Areas::join($dir, $name)];
                $resource = $params['to'];
                break;
            case 'extract':
                $path = Areas::path((string) $request->input('path'));
                $folder = trim((string) $request->input('to', ''));
                $params += ['path' => $path, 'to' => $folder === '' ? $dir : Areas::join($dir, Areas::name($folder, 'to')),
                    'overwrite' => $request->boolean('overwrite'), 'strip_root' => $request->boolean('strip_root')];
                $resource = $path;
                break;
            default:
                abort(404);
        }
        $job = $jobs->start('file.'.$operation, "{$application->slug}:{$area}:{$resource}", $params, $application);

        return redirect()->route('jobs.show', $job);
    }

    // ---- uploads ----------------------------------------------------------------------------

    /**
     * Start a chunked upload: the browser then sends the file in chunks and finishes it.
     */
    public function uploadStart(Request $request, Application $application): JsonResponse
    {
        $area = $this->area($request);
        $dir = Areas::path((string) $request->input('dir', ''), 'dir');
        $relative = Areas::path((string) $request->input('name'), 'name'); // a name, or a/b/c for a folder upload
        if ($relative === '') {
            return response()->json(['message' => 'A file name is needed.'], 422);
        }
        $size = (int) $request->input('size');
        $max = (int) config('cloudops.files.max_upload_bytes');
        if ($size < 0 || $size > $max) {
            return response()->json(['message' => sprintf('%s is larger than the %d MiB allowed.', basename($relative), intdiv($max, 1048576))], 422);
        }
        $id = Transfers::newId();
        $this->transfers->create($id);
        Cache::put("files.upload.{$id}", [
            'user' => Auth::id(), 'application' => $application->id, 'area' => $area, 'path' => Areas::join($dir, $relative),
            'size' => $size, 'overwrite' => $request->boolean('overwrite'),
        ], now()->addHours(6));

        return response()->json(['upload' => $id, 'chunk_bytes' => (int) config('cloudops.files.chunk_bytes')]);
    }

    public function uploadChunk(Request $request, Application $application, string $upload): JsonResponse
    {
        return $this->receiveChunk($request, $this->transfers, $upload, $this->upload($application, $upload)['size']);
    }

    public function uploadFinish(Application $application, string $upload): JsonResponse
    {
        $meta = $this->upload($application, $upload);
        if ($this->transfers->size($upload) !== $meta['size']) {
            return response()->json(['message' => 'The upload is incomplete.'], 409);
        }
        try {
            $r = $this->agent->files('upload', $application->slug, $meta['area'], ['path' => $meta['path'], 'transfer' => $upload,
                'overwrite' => $meta['overwrite'], 'parents' => true]);
        } catch (AgentException $e) {
            return response()->json(['message' => $this->message($e)], $e instanceof AgentError && $e->errorCode === 'conflict' ? 409 : 422);
        } finally {
            $this->transfers->delete($upload);
            Cache::forget("files.upload.{$upload}");
        }

        Activity::log('files.upload', ($r['replaced'] ? 'Replaced ' : 'Uploaded ').$r['path'].' ('.number_format($r['size'] / 1024, 0).' KB)', $application);

        return response()->json(['path' => $r['path'], 'size' => $r['size'], 'replaced' => $r['replaced']]);
    }

    public function uploadCancel(Application $application, string $upload): JsonResponse
    {
        $this->upload($application, $upload);
        $this->transfers->delete($upload);
        Cache::forget("files.upload.{$upload}");

        return response()->json(['cancelled' => true]);
    }

    /**
     * Without JavaScript: a plain form upload of a few small files.
     */
    public function uploadForm(Request $request, Application $application): RedirectResponse
    {
        $area = $this->area($request);
        $dir = Areas::path((string) $request->input('dir', ''), 'dir');
        $request->validate(['files' => ['required', 'array', 'max:20'], 'files.*' => ['file', 'max:10240']]);
        $done = 0;
        /** @var list<UploadedFile> $files */
        $files = $request->file('files');
        foreach ($files as $file) {
            $name = Areas::name($file->getClientOriginalName(), 'files');
            $id = Transfers::newId();
            $file->move(dirname($this->transfers->path($id)), $id);
            try {
                $this->agent->files('upload', $application->slug, $area, ['path' => Areas::join($dir, $name), 'transfer' => $id, 'overwrite' => $request->boolean('overwrite')]);
                Activity::log('files.upload', 'Uploaded '.Areas::join($dir, $name), $application);
                $done++;
            } catch (AgentException $e) {
                return $this->back($application, $area, $dir)->withErrors(['files' => $name.': '.$this->message($e)]);
            } finally {
                $this->transfers->delete($id);
            }
        }

        return $this->back($application, $area, $dir)->with('status', "{$done} file(s) uploaded.");
    }

    // ---- helpers ------------------------------------------------------------------------------

    /**
     * @return array{user: int, application: int, area: string, path: string, size: int, overwrite: bool}
     */
    private function upload(Application $application, string $upload): array
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/', $upload) === 1, 404);
        /** @var array{user: int, application: int, area: string, path: string, size: int, overwrite: bool}|null $meta */
        $meta = Cache::get("files.upload.{$upload}");
        abort_if($meta === null || $meta['user'] !== Auth::id() || $meta['application'] !== $application->id, 404);

        return $meta;
    }

    private function area(Request $request): string
    {
        $area = (string) $request->input('area', $request->query('area', ''));
        abort_unless(Areas::valid($area), 404);

        return $area;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function target(Request $request): array
    {
        $area = $this->area($request);
        $path = Areas::path((string) $request->input('path', $request->query('path', '')));
        abort_if($path === '', 404);

        return [$area, $path];
    }

    /**
     * @return list<string>
     */
    private function selection(Request $request): array
    {
        $paths = $request->input('paths');
        if (! is_array($paths) || $paths === [] || count($paths) > 1000) {
            throw ValidationException::withMessages(['paths' => 'Select at least one file or folder.']);
        }

        return array_values(array_map(fn ($p) => Areas::path(is_string($p) ? $p : '', 'paths'), $paths));
    }

    private function back(Application $application, string $area, string $dir): RedirectResponse
    {
        return redirect()->route('files.index', array_filter(['application' => $application, 'area' => $area, 'path' => $dir], fn ($v) => $v !== ''));
    }

    /**
     * @param  array{0: string, 1: string}  $log  the audit log action and summary
     */
    private function attempt(Application $application, string $area, string $dir, callable $call, string $done, array $log): RedirectResponse
    {
        try {
            $call();
        } catch (AgentException $e) {
            return $this->back($application, $area, $dir)->withErrors(['files' => $this->message($e)]);
        }
        Activity::log($log[0], $log[1], $application);

        return $this->back($application, $area, $dir)->with('status', $done);
    }

    private function message(AgentException $e): string
    {
        return $e instanceof AgentError ? ucfirst($e->getMessage()) : 'The server agent did not answer: '.$e->getMessage();
    }
}
