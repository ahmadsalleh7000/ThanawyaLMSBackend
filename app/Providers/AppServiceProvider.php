<?php

namespace App\Providers;

use App\Contracts\GuardianInvitationTransport;
use App\Services\ConfiguredGuardianInvitationTransport;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GuardianInvitationTransport::class, ConfiguredGuardianInvitationTransport::class);
    }

    public function boot(): void
    {
        TrustProxies::at(config('security.trusted_proxies', []));
        // A school lab or a carrier's shared address puts many students behind one IP: limit guessing
        // per account, and keep a looser per-IP cap so one address still can't try thousands of accounts.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by('account|'.mb_strtolower(trim((string) ($request->input('identity') ?: $request->input('email')))).'|'.$request->ip()),
            Limit::perMinute(100)->by('ip|'.$request->ip()),
        ]);

        View::composer('admin.layout', function ($view): void {
            $admin = auth()->user();
            $view->with([
                'adminHeaderNotifications' => $admin?->userNotifications()->latest()->limit(6)->get() ?? collect(),
                'adminUnreadNotificationCount' => $admin?->userNotifications()->whereNull('read_at')->count() ?? 0,
            ]);
        });

        if (app()->isProduction() && config('deployment.require_https')) {
            URL::forceScheme('https');
        }
        ResetPassword::createUrlUsing(fn (object $user, string $token): string => config('app.frontend_url').'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset())
        );
        $heartbeat = function (): void {
            try {
                Cache::put('ops.queue_worker_heartbeat', now()->toISOString(), now()->addDay());
            } catch (Throwable) {
                // Queue processing must not fail because health telemetry is unavailable.
            }
        };
        Queue::before(fn (JobProcessing $event) => $heartbeat());
        Queue::after(fn (JobProcessed $event) => $heartbeat());
        Queue::exceptionOccurred(fn (JobExceptionOccurred $event) => $heartbeat());
    }
}
