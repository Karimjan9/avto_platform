<?php

namespace App\Providers;

use App\Models\Business;
use App\Models\Listing;
use App\Models\User;
use App\Policies\BusinessPolicy;
use App\Policies\ListingPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Listing::class, ListingPolicy::class);
        Gate::policy(Business::class, BusinessPolicy::class);
        Gate::define('marketplace-admin', fn (User $user) => $user->is_admin);
        RateLimiter::for('marketplace-api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('marketplace-chat', function (Request $request) {
            $user = $request->user();
            abort_if($request->hasHeader('X-Chat-Viewer') && $request->header('X-Chat-Viewer') !== (string) $user->id, 412);
            $token = $user->currentAccessToken();
            $client = $token instanceof \Laravel\Sanctum\PersonalAccessToken
                ? 'token:'.$token->getKey()
                : 'web:'.($request->hasSession() ? hash('sha256', $request->session()->getId()) : $user->id);
            $bucket = match (true) {
                $request->routeIs('api.v1.me.conversations.stream') => 'connect',
                $request->isMethod('PATCH') => 'read',
                $request->isMethod('POST') => 'send',
                default => 'fetch',
            };
            $quota = ['connect' => 30, 'fetch' => 300, 'send' => 60, 'read' => 120][$bucket];

            return [
                Limit::perMinute($quota)->by("chat:$bucket:$client"),
                Limit::perMinute(6 * $quota)->by("chat:$bucket:user:".$user->id),
            ];
        });
        RateLimiter::for('marketplace-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('marketplace-web', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
    }
}
