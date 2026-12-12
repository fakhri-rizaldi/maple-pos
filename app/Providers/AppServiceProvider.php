<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        $this->configureDefaults();

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        // Guests share the café wifi (one IP): budgets are per table token + IP, with a looser per-IP ceiling against token guessing.
        RateLimiter::for('guest-order', fn (Request $request) => Limit::perMinute(10)->by($request->route('token').'|'.$request->ip()));
        RateLimiter::for('guest-view', fn (Request $request) => [
            Limit::perMinute(60)->by($request->route('token').'|'.$request->ip()),
            Limit::perMinute(300)->by('guest-ip|'.$request->ip()),
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
