<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        RateLimiter::for('exam-login', function (Request $request) {
            $identifier = $request->input('nrp');
            $identifier = is_string($identifier) ? Str::lower(trim($identifier)) : '';

            // Students on shared Wi-Fi each have their own login allowance.
            return Limit::perMinute(5)->by($identifier.'|'.$request->ip());
        });
    }
}
