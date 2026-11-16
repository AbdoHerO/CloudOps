<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\Auth\InvitationAcceptController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupStorageController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\EnvironmentController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\JobController;
use App\Http\Controllers\KeptBackupsController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\ManagedDomainController;
use App\Http\Controllers\McpSettingsController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SuspensionController;
use App\Http\Controllers\TlsController;
use App\Http\Controllers\WorkerController;
use Illuminate\Support\Facades\Route;

/*
 * The panel. Every page needs a signed-in owner (password and second factor); there is no sign-up
 * and no web enrolment of an authenticator (both happen on the server's terminal).
 */
Route::middleware('guest')->group(function (): void {
    // The owner account, created in the browser once (SetupController decides who may: 404 otherwise).
    Route::get('/setup', [SetupController::class, 'show'])->name('setup');
    Route::post('/setup', [SetupController::class, 'store'])->name('setup.store')->middleware('throttle:login');
    Route::get('/setup/two-factor', [SetupController::class, 'showTwoFactor'])->name('setup.two-factor');
    Route::post('/setup/two-factor', [SetupController::class, 'confirmTwoFactor'])->name('setup.two-factor.confirm')->middleware('throttle:login');

    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::get('/login/two-factor', [LoginController::class, 'showChallenge'])->name('login.two-factor');
    Route::post('/login/two-factor', [LoginController::class, 'challenge'])->middleware('throttle:login');
    // Accepting an invitation (M10): the code comes in the POST body (the link keeps it after #).
    Route::get('/invitations/accept', [InvitationAcceptController::class, 'show'])->name('invitation.accept');
    Route::post('/invitations/accept', [InvitationAcceptController::class, 'store'])->name('invitation.store')->middleware('throttle:login');
    Route::get('/invitations/two-factor', [InvitationAcceptController::class, 'showTwoFactor'])->name('invitation.two-factor');
    Route::post('/invitations/two-factor', [InvitationAcceptController::class, 'confirmTwoFactor'])->name('invitation.two-factor.confirm')->middleware('throttle:login');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/setup/done', [SetupController::class, 'done'])->name('setup.done');
    Route::get('/', DashboardController::class)->name('dashboard');

    // The video guide, for everyone signed in: the page, then its files (the video with byte ranges).
    Route::get('/guide', [GuideController::class, 'show'])->name('guide.show');
    Route::get('/guide/video', [GuideController::class, 'video'])->name('guide.video');
    Route::get('/guide/captions', [GuideController::class, 'captions'])->name('guide.captions');
    Route::get('/guide/poster', [GuideController::class, 'poster'])->name('guide.poster');

    // Managed domains (M4): AuthorizeWebsite checks the domain's hosting account on every {domain} route.
    Route::prefix('/domains')->name('managed.')->group(function (): void {
        Route::get('/', [ManagedDomainController::class, 'index'])->name('index');
        Route::post('/', [ManagedDomainController::class, 'store'])->name('store')->middleware('can:create-website');
        // Each look runs live checks (DNS, the agent, Cloudflare): limited per user.
        Route::get('/{domain}', [ManagedDomainController::class, 'show'])->name('show')->middleware('throttle:30,1');
        Route::post('/{domain}/check', [ManagedDomainController::class, 'check'])->name('check')->middleware('throttle:30,1');
        Route::post('/{domain}/verify', [ManagedDomainController::class, 'verify'])->name('verify');
        Route::post('/{domain}/secure', [ManagedDomainController::class, 'secure'])->name('secure');
        Route::post('/{domain}/dns', [ManagedDomainController::class, 'connect'])->name('dns.connect');
        Route::delete('/{domain}/dns', [ManagedDomainController::class, 'disconnect'])->name('dns.disconnect');
        Route::post('/{domain}/records', [ManagedDomainController::class, 'setRecord'])->name('records.set');
        Route::delete('/{domain}/records', [ManagedDomainController::class, 'deleteRecord'])->name('records.delete');
        Route::post('/{domain}/hostnames', [ManagedDomainController::class, 'addHostname'])->name('hostnames.add');
        Route::post('/{domain}/hostnames/move', [ManagedDomainController::class, 'moveHostname'])->name('hostnames.move');
        Route::delete('/{domain}/hostnames', [ManagedDomainController::class, 'removeHostname'])->name('hostnames.remove');
        Route::post('/{domain}/suspend', [ManagedDomainController::class, 'suspend'])->name('suspend');
        Route::delete('/{domain}', [ManagedDomainController::class, 'destroy'])->name('destroy');
    });

    Route::get('/https', [TlsController::class, 'index'])->name('https.index');
    Route::post('/https/domains', [TlsController::class, 'storeZone'])->name('https.zones.store')->middleware('can:admin');
    Route::post('/https/renew', [TlsController::class, 'renew'])->name('https.renew')->middleware('can:admin');

    // Hosting accounts (M10): administrators only.
    Route::prefix('/accounts')->name('accounts.')->middleware('can:admin')->group(function (): void {
        Route::get('/', [AccountController::class, 'index'])->name('index');
        Route::post('/', [AccountController::class, 'store'])->name('store');
        Route::post('/move', [AccountController::class, 'move'])->name('move');
        Route::post('/{account}/members', [AccountController::class, 'addMember'])->name('members.store');
        Route::delete('/{account}/members/{user}', [AccountController::class, 'removeMember'])->name('members.destroy');
        Route::delete('/{account}', [AccountController::class, 'destroy'])->name('destroy');
        Route::post('/invitations', [InvitationController::class, 'store'])->name('invitations.store')->middleware('throttle:20,1');
        Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
    });

    // Settings → Kept backups: backups of websites that no longer exist; administrators only.
    Route::prefix('/settings/kept-backups')->name('kept.')->middleware('can:admin')->group(function (): void {
        Route::get('/', [KeptBackupsController::class, 'index'])->name('index');
        Route::delete('/local', [KeptBackupsController::class, 'destroyLocal'])->name('local.destroy');
        Route::post('/remote/verify', [KeptBackupsController::class, 'verifyRemote'])->name('remote.verify')->middleware('throttle:10,1');
        Route::delete('/remote', [KeptBackupsController::class, 'destroyRemote'])->name('remote.destroy');
    });

    // Settings → MCP access: tokens that let an AI agent use the panel (App\Mcp); administrators only.
    Route::prefix('/settings/mcp')->name('mcp.')->middleware('can:admin')->group(function (): void {
        Route::get('/', [McpSettingsController::class, 'index'])->name('index');
        Route::post('/', [McpSettingsController::class, 'store'])->name('store')->middleware('throttle:10,1');
        Route::delete('/{mcpToken}', [McpSettingsController::class, 'destroy'])->name('destroy');
    });

    // Settings → Backup storage (D-23): the off-server R2 bucket; administrators only.
    Route::prefix('/settings/backup-storage')->name('storage.')->middleware('can:admin')->group(function (): void {
        Route::get('/', [BackupStorageController::class, 'show'])->name('show');
        Route::post('/test', [BackupStorageController::class, 'test'])->name('test')->middleware('throttle:10,1');
        Route::post('/', [BackupStorageController::class, 'save'])->name('save')->middleware('throttle:10,1');
        Route::post('/key/confirm', [BackupStorageController::class, 'confirmKey'])->name('key.confirm');
        Route::post('/key/reveal', [BackupStorageController::class, 'revealKey'])->name('key.reveal')->middleware('throttle:5,1');
        Route::post('/key/import', [BackupStorageController::class, 'importKey'])->name('key.import')->middleware('throttle:5,1');
        Route::post('/key/new', [BackupStorageController::class, 'newKey'])->name('key.new')->middleware('throttle:5,1');
        Route::post('/key/activate', [BackupStorageController::class, 'activateKey'])->name('key.activate')->middleware('throttle:10,1');
        Route::post('/key/discard', [BackupStorageController::class, 'discardKey'])->name('key.discard');
        Route::delete('/key/kept/{backupKey}', [BackupStorageController::class, 'forgetKey'])->name('key.forget')->middleware('throttle:5,1');
        Route::post('/toggle', [BackupStorageController::class, 'toggle'])->name('toggle');
        Route::put('/limits', [BackupStorageController::class, 'limits'])->name('limits');
        Route::delete('/', [BackupStorageController::class, 'disconnect'])->name('disconnect');
    });

    Route::get('/activity', [JobController::class, 'index'])->name('jobs.index');
    Route::get('/activity/active', [JobController::class, 'active'])->name('jobs.active');
    Route::get('/activity/log', [AuditController::class, 'index'])->name('audit.index');
    Route::get('/jobs/{job}', [JobController::class, 'show'])->name('jobs.show');
    Route::get('/jobs/{job}/status', [JobController::class, 'status'])->name('jobs.status');
    Route::post('/jobs/{job}/cancel', [JobController::class, 'cancel'])->name('jobs.cancel');

    Route::get('/applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::get('/applications/create', [ApplicationController::class, 'create'])->name('applications.create')->middleware('can:create-website');

    // Create a website from a ZIP (M6).
    Route::prefix('/applications/import')->name('import.')->middleware('can:create-website')->group(function (): void {
        Route::get('/', [ImportController::class, 'create'])->name('create');
        Route::post('/uploads', [ImportController::class, 'uploadStart'])->name('uploads.start');
        Route::post('/uploads/{upload}', [ImportController::class, 'uploadChunk'])->name('uploads.chunk');
        Route::post('/uploads/{upload}/finish', [ImportController::class, 'uploadFinish'])->name('uploads.finish');
        Route::delete('/uploads/{upload}', [ImportController::class, 'uploadCancel'])->name('uploads.cancel');
        Route::get('/{upload}', [ImportController::class, 'review'])->name('review');
        Route::post('/{upload}', [ImportController::class, 'store'])->name('store');
    });
    Route::post('/applications', [ApplicationController::class, 'store'])->name('applications.store')->middleware('can:create-website');
    Route::get('/applications/{application:slug}', [ApplicationController::class, 'show'])->name('applications.show');
    Route::delete('/applications/{application:slug}', [ApplicationController::class, 'destroy'])->name('applications.destroy');
    Route::post('/applications/{application:slug}/suspend', [SuspensionController::class, 'suspend'])->name('applications.suspend');
    Route::post('/applications/{application:slug}/resume', [SuspensionController::class, 'resume'])->name('applications.resume');

    Route::get('/applications/{application:slug}/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
    Route::post('/applications/{application:slug}/deployments', [DeploymentController::class, 'store'])->name('deployments.store');
    Route::post('/applications/{application:slug}/revert', [DeploymentController::class, 'revert'])->name('deployments.revert');
    Route::get('/deployments/{deployment}', [DeploymentController::class, 'show'])->name('deployments.show');

    Route::get('/applications/{application:slug}/domains', [DomainController::class, 'index'])->name('domains.index');
    Route::post('/applications/{application:slug}/domains', [DomainController::class, 'store'])->name('domains.store');
    Route::post('/applications/{application:slug}/domains/primary', [DomainController::class, 'primary'])->name('domains.primary');
    Route::delete('/applications/{application:slug}/domains', [DomainController::class, 'destroy'])->name('domains.destroy');

    Route::get('/applications/{application:slug}/environment', [EnvironmentController::class, 'edit'])->name('environment.edit');
    Route::put('/applications/{application:slug}/environment', [EnvironmentController::class, 'update'])->name('environment.update');
    Route::post('/applications/{application:slug}/environment/variable', [EnvironmentController::class, 'set'])->name('environment.set');
    Route::delete('/applications/{application:slug}/environment/variable', [EnvironmentController::class, 'unset'])->name('environment.unset');

    Route::get('/applications/{application:slug}/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/applications/{application:slug}/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::put('/applications/{application:slug}/settings/hosting', [SettingsController::class, 'hosting'])->name('settings.hosting');
    Route::post('/applications/{application:slug}/restart', [SettingsController::class, 'restart'])->name('settings.restart');

    Route::get('/applications/{application:slug}/database', [DatabaseController::class, 'show'])->name('databases.show');
    Route::post('/applications/{application:slug}/database', [DatabaseController::class, 'store'])->name('databases.store');
    Route::post('/applications/{application:slug}/database/rotate', [DatabaseController::class, 'rotate'])->name('databases.rotate');
    Route::delete('/applications/{application:slug}/database', [DatabaseController::class, 'destroy'])->name('databases.destroy');

    Route::get('/applications/{application:slug}/workers', [WorkerController::class, 'show'])->name('workers.show');
    Route::post('/applications/{application:slug}/workers', [WorkerController::class, 'apply'])->name('workers.apply');
    Route::post('/applications/{application:slug}/workers/restart', [WorkerController::class, 'restart'])->name('workers.restart');
    Route::post('/applications/{application:slug}/scheduler', [WorkerController::class, 'scheduler'])->name('workers.scheduler');

    Route::get('/applications/{application:slug}/logs', [LogController::class, 'show'])->name('logs.show');

    // File Manager (M5): every operation runs in the agent as the website's own user.
    Route::prefix('/applications/{application:slug}/files')->name('files.')->group(function (): void {
        Route::get('/', [FileController::class, 'index'])->name('index');
        Route::get('/edit', [FileController::class, 'edit'])->name('edit');
        Route::put('/content', [FileController::class, 'save'])->name('save');
        Route::get('/download', [FileController::class, 'download'])->name('download');
        Route::post('/folder', [FileController::class, 'mkdir'])->name('mkdir');
        Route::post('/file', [FileController::class, 'createFile'])->name('create');
        Route::post('/rename', [FileController::class, 'rename'])->name('rename');
        Route::post('/move', [FileController::class, 'move'])->name('move');
        Route::post('/upload', [FileController::class, 'uploadForm'])->name('upload');
        Route::post('/uploads', [FileController::class, 'uploadStart'])->name('uploads.start');
        Route::post('/uploads/{upload}', [FileController::class, 'uploadChunk'])->name('uploads.chunk');
        Route::post('/uploads/{upload}/finish', [FileController::class, 'uploadFinish'])->name('uploads.finish');
        Route::delete('/uploads/{upload}', [FileController::class, 'uploadCancel'])->name('uploads.cancel');
        Route::post('/{operation}', [FileController::class, 'job'])->whereIn('operation', ['copy', 'delete', 'archive', 'extract'])->name('job');
    });
    Route::post('/applications/{application:slug}/certificates', [CertificateController::class, 'store'])->name('certificates.store');
    Route::get('/applications/{application:slug}/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/applications/{application:slug}/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('/applications/{application:slug}/backups/restore', [BackupController::class, 'restore'])->name('backups.restore');
    Route::delete('/applications/{application:slug}/backups', [BackupController::class, 'destroy'])->name('backups.destroy');
    // Off-server copies (R2) of this website's backups.
    Route::post('/applications/{application:slug}/backups/remote/upload', [BackupController::class, 'uploadRemote'])->name('backups.remote.upload');
    Route::post('/applications/{application:slug}/backups/remote/verify', [BackupController::class, 'verifyRemote'])->name('backups.remote.verify');
    Route::post('/applications/{application:slug}/backups/remote/fetch', [BackupController::class, 'fetchRemote'])->name('backups.remote.fetch');
    Route::delete('/applications/{application:slug}/backups/remote', [BackupController::class, 'destroyRemote'])->name('backups.remote.destroy');
});
