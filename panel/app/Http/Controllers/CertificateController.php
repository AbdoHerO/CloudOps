<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\Hosting\HostingJobs;
use App\Models\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * HTTPS for one hostname of an application: a Cloudflare Origin CA certificate (the hostname must
 * be proxied through Cloudflare, zone on Full (strict)). The agent makes the key on the server and
 * uses CloudOps' own narrow Cloudflare token; the panel never sees either. It runs as a hosting job.
 */
final class CertificateController
{
    public function store(Request $request, Application $application, HostingJobs $jobs): RedirectResponse
    {
        /** @var array{hostname: string} $data */
        $data = $request->validate(['hostname' => ['required', 'string', 'max:253']]);
        if (! $application->hostnames()->where('hostname', $data['hostname'])->exists()) {
            return back()->withErrors(['certificate' => 'Not a hostname of this application.']);
        }
        $job = $jobs->start('certificate.issue', $data['hostname'], ['hostname' => $data['hostname']], $application);

        return redirect()->route('jobs.show', $job);
    }
}
