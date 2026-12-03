<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
        $perUser = static fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
        RateLimiter::for('login', static function (Request $request) {
            $username = Str::lower(Str::squish((string) $request->input('username', '')));
            $key = ($username !== '' ? $username : 'missing-username').'|'.$request->ip();

            return Limit::perMinute(10)->by($key)->response(
                fn (Request $request, array $headers) => back()
                    ->withErrors(['throttle' => 'Too many sign-in attempts for this account. Please wait one minute, then try again.'])
                    ->withInput($request->only('username'))
            );
        });

        RateLimiter::for('label-read', fn (Request $request) => Limit::perMinute(240)->by($perUser($request)));
        RateLimiter::for('label-import', fn (Request $request) => Limit::perMinute(10)->by($perUser($request)));
        RateLimiter::for('label-design', fn (Request $request) => Limit::perMinute(30)->by($perUser($request)));
        RateLimiter::for('label-delete', fn (Request $request) => Limit::perMinute(30)->by($perUser($request)));
    }
}
