<?php

namespace App\Providers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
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
        date_default_timezone_set(config('app.timezone', 'Asia/Damascus'));
        Carbon::setLocale('ar');

        Gate::before(function ($user, $ability) {
            if (
                (int) $user->getRawOriginal('is_admin') === 2 ||
                in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
                (method_exists($user, 'hasRole') && $user->hasRole('super-admin'))
            ) {
                return true;
            }

            return null;
        });
    }
}
