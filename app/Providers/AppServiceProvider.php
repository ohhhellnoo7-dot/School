<?php

namespace App\Providers;

use App\Policies\SchoolRecordPolicy;
use App\Support\SchoolModules;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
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
        $this->app->scoped(\App\Services\EmployeeSalaryRates::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $input = $request->input('email');
            $email = is_string($input) ? mb_strtolower(trim($input)) : '';

            return [
                Limit::perMinute(120)->by('ip:'.$request->ip()),
                Limit::perMinute(6)->by('account:'.$request->ip().'|'.$email)
                    ->after(fn () => $request->attributes->get('login_failed') === true),
            ];
        });

        foreach (SchoolModules::all() as $module) {
            Gate::policy($module['model'], SchoolRecordPolicy::class);
        }
        Paginator::useBootstrapFive();
    }
}
