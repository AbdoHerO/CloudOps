<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\EnvFile;
use App\Applications\Provisioner;
use App\Files\Transfers;
use App\Files\ZipInspector;
use App\Http\Controllers\Concerns\ReceivesChunks;
use App\Jobs\Hosting\HostingJobs;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Create a website from a ZIP: upload it (chunked, to the transfer folder), let the panel look
 * inside it, review what was detected, then create the website and import it as a hosting job
 * (extracted by the agent as the website's user, then deployed with the usual checks).
 */
final class ImportController
{
    use ReceivesChunks;

    public function __construct(private readonly Transfers $transfers) {}

    public function create(): View
    {
        return view('import.create', ['chunkBytes' => (int) config('cloudops.files.chunk_bytes'), 'maxUpload' => (int) config('cloudops.files.max_upload_bytes')]);
    }

    public function uploadStart(Request $request): JsonResponse
    {
        $name = basename(trim((string) $request->input('name')));
        $size = (int) $request->input('size');
        $max = (int) config('cloudops.files.max_upload_bytes');
        if (! str_ends_with(strtolower($name), '.zip') || preg_match('/[\x00-\x1f\x7f]/', $name) === 1 || strlen($name) > 255) {
            return response()->json(['message' => 'Choose a .zip file of your website.'], 422);
        }
        if ($size <= 0 || $size > $max) {
            return response()->json(['message' => sprintf('The ZIP must be between 1 byte and %d MiB.', intdiv($max, 1048576))], 422);
        }
        $id = Transfers::newId();
        $this->transfers->create($id);
        Cache::put("import.{$id}", ['user' => Auth::id(), 'name' => $name, 'size' => $size, 'inspection' => null], now()->addHours(6));

        return response()->json(['upload' => $id, 'chunk_bytes' => (int) config('cloudops.files.chunk_bytes')]);
    }

    public function uploadChunk(Request $request, string $upload): JsonResponse
    {
        return $this->receiveChunk($request, $this->transfers, $upload, $this->upload($upload)['size']);
    }

    /**
     * The upload is complete: look inside it and send the browser to the review.
     */
    public function uploadFinish(string $upload): JsonResponse
    {
        $meta = $this->upload($upload);
        if ($this->transfers->size($upload) !== $meta['size']) {
            return response()->json(['message' => 'The upload is incomplete.'], 409);
        }
        try {
            $meta['inspection'] = ZipInspector::inspect($this->transfers->path($upload), $meta['name']);
        } catch (RuntimeException $e) {
            $this->forget($upload);

            return response()->json(['message' => $e->getMessage()], 422);
        }
        Cache::put("import.{$upload}", $meta, now()->addHours(6));

        return response()->json(['redirect' => route('import.review', $upload)]);
    }

    public function uploadCancel(string $upload): JsonResponse
    {
        $this->upload($upload);
        $this->forget($upload);

        return response()->json(['cancelled' => true]);
    }

    public function review(string $upload, Agent $agent): View|RedirectResponse
    {
        $meta = $this->upload($upload);
        if ($meta['inspection'] === null) {
            return redirect()->route('import.create')->withErrors(['import' => 'Upload the ZIP again.']);
        }
        $zones = [];
        try {
            $zones = Access::suggestedZones($agent->tlsStatus()['zones']);
        } catch (AgentException) {
            // suggestions only
        }

        return view('import.review', ['upload' => $upload, 'meta' => $meta, 'found' => $meta['inspection'], 'zones' => $zones, 'accounts' => Access::user()->creatableAccounts()]);
    }

    public function store(Request $request, string $upload, Provisioner $provisioner, HostingJobs $jobs): RedirectResponse
    {
        $meta = $this->upload($upload);
        $found = $meta['inspection'] ?? null;
        if ($found === null || $found['type'] === 'unknown') {
            return redirect()->route('import.create')->withErrors(['import' => 'This archive has no index.php or index.html: it cannot be published as a website.']);
        }
        /** @var array{name?: ?string, slug: string, type: string, document_root: string, php_version?: ?string, primary_domain: string, additional_domains?: ?string, environment?: ?string} $data */
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'slug' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,24}[a-z0-9]$/', 'not_in:create,import'],
            'type' => ['required', 'in:laravel,php,static'],
            'document_root' => ['required', 'in:public,.'],
            'php_version' => ['nullable', 'required_if:type,laravel,php', 'in:8.3'],
            'primary_domain' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME],
            'additional_domains' => ['nullable', 'string', 'max:2300'],
            'environment' => ['nullable', 'string', 'max:16000'],
        ], ['primary_domain.regex' => 'The domain must be a lower-case hostname such as shop.example.com.']);
        if ($data['type'] === 'laravel' && $found['type'] !== 'laravel') {
            return back()->withInput()->withErrors(['type' => 'The archive is not a Laravel application: choose PHP.']);
        }
        if ($data['type'] === 'static' && $found['type'] !== 'static') {
            return back()->withInput()->withErrors(['type' => 'The archive has PHP files: a static website would not run them. Choose PHP.']);
        }
        if ($data['type'] === 'laravel' && $request->boolean('migrate') && ! $request->boolean('database')) {
            return back()->withInput()->withErrors(['database' => 'Creating the database tables needs a database: keep "Create a MySQL database" ticked, or untick the tables.']);
        }
        $hostnames = [$data['primary_domain']];
        foreach (array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['additional_domains'] ?? '')) ?: [])) as $h) {
            if (preg_match(ApplicationController::HOSTNAME, $h) !== 1) {
                return back()->withInput()->withErrors(['additional_domains' => "{$h} is not a valid hostname."]);
            }
            $hostnames = array_values(array_unique([...$hostnames, $h]));
        }
        [$vars, $problem] = EnvFile::parseAssignments((string) ($data['environment'] ?? ''));
        if ($problem !== null) {
            return back()->withInput()->withErrors(['environment' => $problem]);
        }
        $account = Access::newWebsiteAccount($request);
        if ($account === null) {
            return back()->withInput()->withErrors(['account' => 'Choose one of your hosting accounts.']);
        }
        if (($taken = Access::hostnameTaken($hostnames) ?? Access::domainRefusal($hostnames, $account->id)) !== null) {
            return back()->withInput()->withErrors(['primary_domain' => $taken]);
        }
        $laravel = $data['type'] === 'laravel';
        try {
            $created = $provisioner->create($data['slug'], $data['type'], $data['php_version'] ?? '8.3', $hostnames, '', '', [
                'account' => $account->id,
                'source' => 'upload', 'name' => $data['name'] ?? null, 'document_root' => $data['document_root'],
                'database' => $data['type'] !== 'static' && $request->boolean('database'), 'environment' => $vars,
                'migrate_on_deploy' => $laravel && $request->boolean('migrate'),
                'workers' => $laravel ? (int) $request->input('workers', 0) : 0, 'scheduler' => $laravel && $request->boolean('scheduler'),
                'adopt_backups' => Access::user()->is_admin && $request->boolean('adopt_backups'),
            ]);
        } catch (AgentError $e) {
            return back()->withInput()->withErrors(['slug' => Access::refusal($e)])->with('offer_adopt', Access::offersAdoption($e));
        } catch (AgentException $e) {
            return back()->withInput()->withErrors(['slug' => $e->getMessage()]);
        }
        Cache::forget("import.{$upload}"); // the transfer file now belongs to the import job
        Activity::log('website.import', "Created the website {$data['slug']} (".implode(', ', $hostnames).") from {$meta['name']}", $created['application']);
        $job = $jobs->start('application.import', $created['application']->slug, ['transfer' => $upload, 'archive' => $meta['name'],
            'migrate' => $laravel && $request->boolean('migrate')], $created['application']);

        return redirect()->route('jobs.show', $job)->with('status', $created['warnings'] === [] ? null : implode(' ', $created['warnings']));
    }

    /**
     * @return array{user: int, name: string, size: int, inspection: ?array<string, mixed>}
     */
    private function upload(string $upload): array
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/', $upload) === 1, 404);
        /** @var array{user: int, name: string, size: int, inspection: ?array<string, mixed>}|null $meta */
        $meta = Cache::get("import.{$upload}");
        abort_if($meta === null || $meta['user'] !== Auth::id(), 404);

        return $meta;
    }

    private function forget(string $upload): void
    {
        $this->transfers->delete($upload);
        Cache::forget("import.{$upload}");
    }
}
