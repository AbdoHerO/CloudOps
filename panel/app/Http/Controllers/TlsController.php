<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * HTTPS: managed domains and their certificates. A managed domain gets one Cloudflare Origin CA
 * certificate for the domain and its first-level wildcard; every application hostname under it
 * is then served over HTTPS without a further step, and certificates renew automatically. The
 * keys and CloudOps' Cloudflare token stay on the server: the panel only sees names and dates.
 */
final class TlsController
{
    public function index(Agent $agent): View
    {
        $status = null;
        $agentError = null;
        try {
            $status = $agent->tlsStatus();
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('https.index', ['status' => $status, 'agentError' => $agentError]);
    }

    public function storeZone(Request $request, Agent $agent): RedirectResponse
    {
        /** @var array{zone: string} $data */
        $data = $request->validate([
            'zone' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME],
        ], ['zone.regex' => 'Enter the domain in lower case, such as example.com.']);
        try {
            $run = $agent->addManagedDomain($data['zone']);
        } catch (AgentError $e) {
            return back()->withInput()->withErrors(['zone' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withInput()->withErrors(['zone' => $e->getMessage()]);
        }

        return redirect()->route('https.index')->with('status', "{$data['zone']} is a managed domain: ".self::summary($run));
    }

    public function renew(Agent $agent): RedirectResponse
    {
        try {
            $run = $agent->renewCertificates();
        } catch (AgentError $e) {
            return redirect()->route('https.index')->withErrors(['renew' => "{$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return redirect()->route('https.index')->withErrors(['renew' => $e->getMessage()]);
        }

        return redirect()->route('https.index')->with('status', 'Certificates checked: '.self::summary($run));
    }

    /**
     * @param  array{failed: int, results: list<array<string, string>>}  $run
     */
    public static function summary(array $run): string
    {
        $count = array_count_values(array_map(fn (array $r): string => (string) $r['action'], $run['results']));
        $parts = [];
        foreach (['issued' => 'issued', 'renewed' => 'renewed', 'valid' => 'valid', 'site_updated' => 'site(s) updated', 'removed' => 'removed', 'failed' => 'failed', 'site_failed' => 'site(s) refused'] as $action => $label) {
            if (($count[$action] ?? 0) > 0) {
                $parts[] = "{$count[$action]} {$label}";
            }
        }

        return $parts === [] ? 'nothing to do.' : implode(', ', $parts).'.';
    }
}
