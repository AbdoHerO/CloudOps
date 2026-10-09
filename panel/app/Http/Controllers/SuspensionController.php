<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Suspend a website (take it offline without deleting anything) and resume it. Owners and
 * administrators (the website's "delete" ability). While suspended, every address answers 503
 * with a neutral "temporarily unavailable" page over HTTPS; queue workers and the scheduler are
 * stopped; deployments wait. Files, database, backups, certificates and settings stay.
 */
final class SuspensionController
{
    public function suspend(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        if ($request->input('confirm_suspend') !== $application->slug) {
            return back()->withErrors(['confirm_suspend' => 'Type the website identifier exactly to suspend it.']);
        }
        try {
            $r = $agent->suspendApplication($application->slug, $application->slug);
        } catch (AgentError $e) {
            return back()->withErrors(['confirm_suspend' => Access::refusal($e)]);
        } catch (AgentException $e) {
            return back()->withErrors(['confirm_suspend' => $e->getMessage()]);
        }
        $application->forceFill(['suspended_at' => $application->suspended_at ?? now()])->save();
        Activity::log('website.suspend', 'Suspended the website: its addresses show "temporarily unavailable"'
            .(($r['workers_stopped'] && $r['scheduler_stopped']) ? '' : ' (some workers or the scheduler could not be stopped)'), $application);

        return back()->with('status', "{$application->label()} is suspended: visitors see \"temporarily unavailable\". Nothing was deleted; resume it here.");
    }

    public function resume(Application $application, Agent $agent): RedirectResponse
    {
        try {
            $r = $agent->resumeApplication($application->slug);
        } catch (AgentError $e) {
            return back()->withErrors(['resume' => Access::refusal($e)]);
        } catch (AgentException $e) {
            return back()->withErrors(['resume' => $e->getMessage()]);
        }
        $application->forceFill(['suspended_at' => null])->save();
        Activity::log('website.resume', 'Resumed the website'.($r['workers'] > 0 ? " ({$r['workers']} queue workers started again)" : ''), $application);

        return back()->with('status', "{$application->label()} is online again.");
    }
}
