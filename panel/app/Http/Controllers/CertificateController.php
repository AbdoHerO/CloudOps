<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * HTTPS for one hostname of an application: a Cloudflare Origin CA certificate (the hostname must
 * be proxied through Cloudflare, zone on Full (strict)). The agent makes the key on the server and
 * uses CloudOps' own narrow Cloudflare token; the panel never sees either.
 */
final class CertificateController
{
    public function store(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{hostname: string} $data */
        $data = $request->validate(['hostname' => ['required', 'string', 'max:253']]);
        if (! $application->hostnames()->where('hostname', $data['hostname'])->exists()) {
            return back()->withErrors(['certificate' => 'Not a hostname of this application.']);
        }
        try {
            $r = $agent->issueCertificate($application->slug, $data['hostname']);
        } catch (AgentError $e) {
            return back()->withErrors(['certificate' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['certificate' => $e->getMessage()]);
        }

        return back()->with('status', "{$r['hostname']} is served over HTTPS (Origin CA certificate valid until {$r['not_after']}).");
    }
}
