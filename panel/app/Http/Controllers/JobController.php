<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\Hosting\HostingJobs;
use App\Models\BackupRun;
use App\Models\Deployment;
use App\Models\HostingJob;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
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
        return view('jobs.index', ['items' => self::activity(60), 'running' => self::running()]);
    }

    /**
     * How many of the user's operations are queued or running.
     */
    public static function running(): int
    {
        return self::jobs()->active()->count() + self::deployments()->whereNotIn('status', Deployment::FINISHED)->count()
            + self::backups()->whereIn('status', ['pending', 'running'])->count();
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
        $jobs = self::jobs()->active()->latest('id')->limit(5)->get();

        return response()->json([
            'count' => self::running(),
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
        $jobs = self::jobs()->with('application')->latest('id')->limit($limit)->get()->map(fn (HostingJob $j) => [
            'kind' => 'job', 'title' => $j->label(), 'resource' => $j->resource, 'status' => $j->status, 'stage' => $j->error ?? $j->stage,
            'progress' => $j->progress, 'at' => $j->created_at, 'url' => route('jobs.show', $j), 'by' => $j->requested_by,
        ]);
        $deployments = self::deployments()->with('application')->latest('id')->limit($limit)->get()->map(fn (Deployment $d) => [
            'kind' => 'deployment', 'title' => 'Deployment #'.$d->id, 'resource' => $d->application->label(), 'status' => $d->status,
            'stage' => $d->error_step !== null ? Deployment::stepLabel($d->error_step).' failed' : null, 'progress' => null,
            'at' => $d->created_at, 'url' => route('deployments.show', $d), 'by' => $d->requested_by,
        ]);
        $backups = self::backups()->with('application')->latest('id')->limit($limit)->get()->map(fn (BackupRun $b) => [
            'kind' => 'backup', 'title' => $b->kind === 'restore' ? 'Restore' : 'Backup', 'resource' => $b->application->label(),
            'status' => $b->status, 'stage' => $b->message, 'progress' => null, 'at' => $b->created_at,
            'url' => route('backups.index', $b->application), 'by' => $b->requested_by,
        ]);

        return $jobs->concat($deployments)->concat($backups)->sortByDesc(fn (array $i) => $i['at']?->getTimestamp() ?? 0)->take($limit)->values();
    }

    /**
     * The jobs the user may follow: their websites', and server-level jobs they asked for (every
     * job for an administrator).
     *
     * @return Builder<HostingJob>
     */
    private static function jobs(): Builder
    {
        $user = Access::user();

        return HostingJob::query()->when(! $user->is_admin, fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->whereIn('application_id', Access::websites()->select('id'))
            ->orWhere(fn (Builder $q) => $q->whereNull('application_id')->where('requested_by', "user:{$user->id}"))));
    }

    /**
     * @return Builder<Deployment>
     */
    private static function deployments(): Builder
    {
        return Deployment::query()->whereIn('application_id', Access::websites()->select('id'));
    }

    /**
     * @return Builder<BackupRun>
     */
    private static function backups(): Builder
    {
        return BackupRun::query()->whereIn('application_id', Access::websites()->select('id'));
    }
}
