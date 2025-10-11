<?php

namespace App\Providers;

use App\Services\AdvancedEmailValidator;
use App\Services\DisposableEmailService;
use App\Services\OptimizedSMTPValidator;
use App\Services\SMTPValidator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register the legacy SMTP validator for backward compatibility
        $this->app->singleton(SMTPValidator::class, function ($app) {
            return new SMTPValidator();
        });

        // Register new optimized services
        $this->app->singleton(DisposableEmailService::class, function ($app) {
            return new DisposableEmailService();
        });

        $this->app->singleton(OptimizedSMTPValidator::class, function ($app) {
            return new OptimizedSMTPValidator();
        });

        $this->app->singleton(AdvancedEmailValidator::class, function ($app) {
            return new AdvancedEmailValidator(
                $app->make(DisposableEmailService::class),
                $app->make(OptimizedSMTPValidator::class)
            );
        });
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
