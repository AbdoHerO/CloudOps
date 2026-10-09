<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\Hosting\HostingJobs;
use App\Models\BackupRun;
use App\Models\Deployment;
use App\Models\HostingJob;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;

/**
 * Activity: what the server is doing and has done. Hosting jobs, deployments and backups in one
 * list, newest first; a job page follows a running job live (it polls status()).
 */
final class JobController
{
    public function index(): View
    {
        return view('jobs.index', ['items' => self::activity(60), 'running' => HostingJob::query()->active()->count()
            + Deployment::query()->whereNotIn('status', Deployment::FINISHED)->count()
            + BackupRun::query()->whereIn('status', ['pending', 'running'])->count()]);
    }

    public function show(HostingJob $job): View
    {
        $job->load('application');

        return view('jobs.show', ['job' => $job]);
    }

    public function status(HostingJob $job): JsonResponse
    {
        return response()->json($job->snapshot());
    }

    /**
     * How many operations are running, for the indicator in the top bar.
     */
    public function active(): JsonResponse
    {
        $jobs = HostingJob::query()->active()->latest('id')->limit(5)->get();

        return response()->json([
            'count' => $jobs->count() + Deployment::query()->whereNotIn('status', Deployment::FINISHED)->count()
                + BackupRun::query()->whereIn('status', ['pending', 'running'])->count(),
            'jobs' => $jobs->map(fn (HostingJob $j) => ['id' => $j->id, 'label' => $j->label(), 'resource' => $j->resource, 'stage' => $j->stage, 'progress' => $j->progress])->all(),
        ]);
    }

    public function cancel(HostingJob $job, HostingJobs $jobs): RedirectResponse
    {
        return $jobs->cancel($job)
            ? back()->with('status', 'Cancelled before it started.')
            : back()->withErrors(['job' => 'It has already started: it finishes so that nothing is left half done.']);
    }

    /**
     * The newest hosting jobs, deployments and backup runs as one list.
     *
     * @return Collection<int, array{kind: string, title: string, resource: string, status: string, stage: ?string, progress: ?int, at: ?Carbon, url: string, by: string}>
     */
    public static function activity(int $limit): Collection
    {
        $jobs = HostingJob::query()->with('application')->latest('id')->limit($limit)->get()->map(fn (HostingJob $j) => [
            'kind' => 'job', 'title' => $j->label(), 'resource' => $j->resource, 'status' => $j->status, 'stage' => $j->error ?? $j->stage,
            'progress' => $j->progress, 'at' => $j->created_at, 'url' => route('jobs.show', $j), 'by' => $j->requested_by,
        ]);
        $deployments = Deployment::query()->with('application')->latest('id')->limit($limit)->get()->map(fn (Deployment $d) => [
            'kind' => 'deployment', 'title' => 'Deployment #'.$d->id, 'resource' => $d->application->label(), 'status' => $d->status,
            'stage' => $d->error_step !== null ? Deployment::stepLabel($d->error_step).' failed' : null, 'progress' => null,
            'at' => $d->created_at, 'url' => route('deployments.show', $d), 'by' => $d->requested_by,
        ]);
        $backups = BackupRun::query()->with('application')->latest('id')->limit($limit)->get()->map(fn (BackupRun $b) => [
            'kind' => 'backup', 'title' => $b->kind === 'restore' ? 'Restore' : 'Backup', 'resource' => $b->application->label(),
            'status' => $b->status, 'stage' => $b->message, 'progress' => null, 'at' => $b->created_at,
            'url' => route('backups.index', $b->application), 'by' => $b->requested_by,
        ]);

        return $jobs->concat($deployments)->concat($backups)->sortByDesc(fn (array $i) => $i['at']?->getTimestamp() ?? 0)->take($limit)->values();
    }
}
