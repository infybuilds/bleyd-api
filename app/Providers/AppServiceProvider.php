<?php

namespace App\Providers;

use App\Models\Tournament;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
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
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Verify your Bleyd account')
                ->greeting('Welcome to Bleyd!')
                ->line('Thanks for signing up. Please verify your email address to activate your account and start joining tournaments.')
                ->action('Verify Email', $url)
                ->line('If you did not create this account, you can safely ignore this email.')
                ->salutation('Regards, Bleyd PH');
        });

        Route::bind('tournament', function (string $value): Tournament {
            if (ctype_digit($value)) {
                return Tournament::query()->findOrFail((int) $value);
            }

            return Tournament::query()
                ->where('slug', $value)
                ->firstOrFail();
        });

        RateLimiter::for('auth-register', function (Request $request): Limit {
            return Limit::perMinute((int) config('auth.rate_limits.register_per_minute', 5))
                ->by((string) $request->ip());
        });

        RateLimiter::for('auth-login', function (Request $request): Limit {
            $identifier = strtolower(trim((string) ($request->input('login') ?: $request->input('email') ?: 'unknown')));

            return Limit::perMinute((int) config('auth.rate_limits.login_per_minute', 10))
                ->by((string) $request->ip().'|'.$identifier);
        });

        RateLimiter::for('auth-resend-verification', function (Request $request): Limit {
            $identifier = strtolower(trim((string) ($request->input('email') ?: 'unknown')));

            return Limit::perMinute((int) config('auth.rate_limits.resend_verification_per_minute', 6))
                ->by((string) $request->ip().'|'.$identifier);
        });
    }
}
