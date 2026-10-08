<?php

namespace App\Providers;

use App\Agent\AgentClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AgentClient::class, fn (): AgentClient => AgentClient::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per address, on top of the per-account limits in LoginController.
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(20)->by('login|'.$request->ip()));
        RateLimiter::for('webhooks', fn (Request $request): Limit => Limit::perMinute((int) config('cloudops.webhooks.per_minute'))
            ->by('webhooks|'.$request->ip()));
    }
}
