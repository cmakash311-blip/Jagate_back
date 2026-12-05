<?php

namespace App\Providers;

use App\Core\Tenancy\TenantContext;
use App\Modules\Platform\Console\CreateSuperAdminCommand;
use App\Modules\Platform\Console\SyncSubscriptionsCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class, fn () => new TenantContext());

        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateSuperAdminCommand::class,
                SyncSubscriptionsCommand::class,
            ]);
        }
    }

    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth-login', function (Request $request) {
            $identifier = strtolower((string) $request->input('email', $request->input('phone', '')));
            return [
                Limit::perMinute(10)->by($request->ip()),
                Limit::perMinute(5)->by($identifier.'|'.$request->ip()),
            ];
        });

        RateLimiter::for('auth-otp', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });
    }
}
