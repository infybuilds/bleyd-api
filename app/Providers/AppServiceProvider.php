<?php

namespace App\Providers;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentRound;
use App\Models\TournamentStation;
use App\Models\WalletTransaction;
use App\Observers\TournamentActivityObserver;
use App\Policies\TournamentPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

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
        $this->validateRuntimeConfiguration();

        Gate::policy(Tournament::class, TournamentPolicy::class);

        foreach ([
            Tournament::class,
            TournamentRegistration::class,
            TournamentPlayer::class,
            TournamentRound::class,
            TournamentMatch::class,
            TournamentStation::class,
            WalletTransaction::class,
        ] as $model) {
            $model::observe(TournamentActivityObserver::class);
        }

        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Verify your Bleyd account')
                ->greeting('Welcome to Bleyd!')
                ->line('Thanks for signing up. Please verify your email address to activate your account and start joining tournaments.')
                ->action('Verify Email', $url)
                ->line('If you did not create this account, you can safely ignore this email.')
                ->salutation('Regards, Bleyd PH');
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $frontendBaseUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            $resetToken = rawurlencode($token);
            $email = rawurlencode((string) $notifiable->getEmailForPasswordReset());

            return "{$frontendBaseUrl}/reset-password?token={$resetToken}&email={$email}";
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $frontendBaseUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            $resetToken = rawurlencode($token);
            $email = rawurlencode((string) $notifiable->getEmailForPasswordReset());
            $resetUrl = "{$frontendBaseUrl}/reset-password?token={$resetToken}&email={$email}";

            return (new MailMessage)
                ->subject('Reset your Bleyd password')
                ->greeting('Reset your Bleyd password')
                ->line('We received a request to reset the password for your Bleyd account.')
                ->action('Reset Password', $resetUrl)
                ->line('If you did not request a password reset, you can safely ignore this email.')
                ->line('For your security, this reset link should only be used by you.')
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

        RateLimiter::for('duel-current', function (Request $request): Limit {
            $userId = (int) ($request->user()?->id ?? 0);

            return Limit::perMinute((int) config('duel.current_per_minute', 30))
                ->by((string) $request->ip().'|'.$userId);
        });
    }

    private function validateRuntimeConfiguration(): void
    {
        $cacheStores = (array) config('cache.stores', []);
        $cacheStore = trim((string) config('cache.default', ''));

        if ($cacheStore === '') {
            throw new InvalidArgumentException(
                'CACHE_STORE is empty. Set CACHE_STORE to one of: '.implode(', ', array_keys($cacheStores)).'.'
            );
        }

        if (! array_key_exists($cacheStore, $cacheStores)) {
            throw new InvalidArgumentException(
                "CACHE_STORE [{$cacheStore}] is not defined. Available stores: ".implode(', ', array_keys($cacheStores)).'.'
            );
        }

        $queueConnection = trim((string) config('queue.default', ''));
        $queueConnections = (array) config('queue.connections', []);
        if ($queueConnection !== '' && ! array_key_exists($queueConnection, $queueConnections)) {
            throw new InvalidArgumentException(
                "QUEUE_CONNECTION [{$queueConnection}] is not defined. Available connections: ".implode(', ', array_keys($queueConnections)).'.'
            );
        }

        $sessionDriver = trim((string) config('session.driver', ''));
        $sessionStore = config('session.store');
        if ($sessionDriver === 'cache') {
            $resolvedSessionStore = trim((string) ($sessionStore ?: $cacheStore));
            if ($resolvedSessionStore === '' || ! array_key_exists($resolvedSessionStore, $cacheStores)) {
                throw new InvalidArgumentException(
                    "SESSION_DRIVER=cache requires a valid cache store. Current session store: [{$resolvedSessionStore}]."
                );
            }
        }
    }
}
