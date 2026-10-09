<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\HostingJob;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The account boundary for every route about one website or managed domain (M10, M4). A website,
 * domain, deployment or job outside the user's accounts answers 404, as if it did not exist;
 * inside them, the user's role must allow the route's ability (ApplicationPolicy, DomainPolicy),
 * otherwise 403. A route about a website or domain that is missing from ABILITIES is refused:
 * new routes are closed until they are listed.
 */
final class AuthorizeWebsite
{
    /** @var array<string, string> route name (exact, then pattern in order) => ability */
    public const ABILITIES = [
        'applications.show' => 'view',
        'applications.destroy' => 'delete',
        'applications.suspend' => 'delete',
        'applications.resume' => 'delete',
        'deployments.index' => 'view',
        'deployments.show' => 'view',
        'deployments.store' => 'operate',
        'deployments.revert' => 'operate',
        'domains.index' => 'view',
        'domains.*' => 'operate',
        'environment.*' => 'operate',
        'settings.*' => 'operate',
        'databases.destroy' => 'delete',
        'databases.*' => 'operate',
        'workers.show' => 'view',
        'workers.*' => 'operate',
        'logs.*' => 'operate',
        'files.*' => 'operate',
        'certificates.*' => 'operate',
        'backups.index' => 'view',
        'backups.destroy' => 'delete',
        'backups.remote.destroy' => 'delete',
        'backups.*' => 'operate',
        'jobs.show' => 'view',
        'jobs.status' => 'view',
        'jobs.cancel' => 'operate',
        // Managed domains (M4): DomainPolicy.
        'managed.show' => 'view',
        'managed.check' => 'view',
        'managed.secure' => 'operate',
        'managed.records.*' => 'operate',
        'managed.hostnames.*' => 'operate',
        'managed.dns.*' => 'delete',
        'managed.destroy' => 'delete',
        'managed.suspend' => 'admin',
        'managed.verify' => 'admin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return $next($request);
        }
        $about = array_intersect(array_keys($route->parameters()), ['application', 'deployment', 'job', 'domain']);
        if ($about === []) {
            return $next($request);
        }
        $user = $request->user();
        $ability = self::ability((string) $route->getName());
        abort_unless($user instanceof User && $ability !== null, 403);

        $domain = $route->parameter('domain');
        if ($domain !== null) {
            abort_unless($domain instanceof Domain, 403);
            $gate = Gate::forUser($user);
            abort_unless($gate->allows('view', $domain), 404);
            abort_unless($gate->allows($ability, $domain), 403, 'Your role in this hosting account does not allow this.');

            return $next($request);
        }

        $application = $route->parameter('application');
        $deployment = $route->parameter('deployment');
        $job = $route->parameter('job');
        if ($deployment instanceof Deployment) {
            $application = $deployment->application;
        } elseif ($job instanceof HostingJob) {
            $application = $job->application;
            if ($application === null) {
                // A server-level job (securing a domain, renewing every certificate): its requester or an administrator.
                abort_unless($user->is_admin || $job->requested_by === "user:{$user->id}", 404);

                return $next($request);
            }
        }
        abort_unless($application instanceof Application, 403); // a parameter that was not bound: closed

        $gate = Gate::forUser($user);
        abort_unless($gate->allows('view', $application), 404);
        abort_unless($gate->allows($ability, $application), 403, 'Your role in this hosting account does not allow this.');

        return $next($request);
    }

    public static function ability(string $name): ?string
    {
        if (isset(self::ABILITIES[$name])) {
            return self::ABILITIES[$name];
        }
        foreach (self::ABILITIES as $pattern => $ability) {
            if (str_contains($pattern, '*') && Str::is($pattern, $name)) {
                return $ability;
            }
        }

        return null;
    }
}
