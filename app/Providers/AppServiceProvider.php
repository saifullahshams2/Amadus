<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // When application is not yet installed, fallback session and cache to file storage
        // to prevent database table lookup failures before migrations have run.
        if (! file_exists(storage_path('installed')) && ! $this->app->environment('testing')) {
            if (config('session.driver') === 'database') {
                config(['session.driver' => 'file']);
            }
            if (config('cache.default') === 'database') {
                config(['cache.default' => 'file']);
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Bind password reset links to the configured application URL so the
        // link origin cannot be poisoned via Host/X-Forwarded-Host headers.
        ResetPassword::createUrlUsing(function ($notifiable, string $token) {
            $email = $notifiable->getEmailForPasswordReset();
            $base = rtrim(config('app.url'), '/');

            return "{$base}/reset-password/{$token}?email=".urlencode($email);
        });
    }
}
