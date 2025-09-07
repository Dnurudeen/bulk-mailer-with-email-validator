<?php

namespace App\Providers;

use App\Services\SMTPValidator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // $this->app->singleton(SMTPValidator::class, function ($app) {
        //     return new SMTPValidator();
        // });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ini_set('max_execution_time', 30000);
        set_time_limit(30000);
    }
}
