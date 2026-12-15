<?php

namespace App\Providers;

use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\StripePaymentService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGatewayInterface::class, StripePaymentService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('auth', function (Request $request): array {
            $ip = (string) ($request->ip() ?? 'unknown');
            $emailKey = $this->extractRateLimitEmailKey($request);

            return [
                Limit::perMinute((int) config('bookboost.rate_limits.auth', 20))->by($emailKey.'|'.$ip),
                Limit::perMinute((int) config('bookboost.rate_limits.auth_ip', 60))->by('ip:'.$ip),
            ];
        });

        RateLimiter::for('public-forms', function (Request $request): array {
            $ip = (string) ($request->ip() ?? 'unknown');
            $emailKey = $this->extractRateLimitEmailKey($request);

            return [
                Limit::perMinute((int) config('bookboost.rate_limits.public_forms', 15))->by($emailKey.'|'.$ip),
                Limit::perMinute((int) config('bookboost.rate_limits.public_forms_ip', 60))->by('ip:'.$ip),
            ];
        });

        RateLimiter::for('checkout', function (Request $request): Limit {
            return Limit::perMinute((int) config('bookboost.rate_limits.checkout', 15))
                ->by((string) ($request->user()?->id ?? $request->ip() ?? 'unknown'));
        });
    }

    /**
     * Normalize email input into a stable NAT-safe rate-limit bucket key.
     */
    private function extractRateLimitEmailKey(Request $request): string
    {
        $email = $request->input('email');
        if (! is_string($email)) {
            return 'anonymous';
        }

        $normalized = mb_strtolower(trim($email));

        return $normalized !== '' ? $normalized : 'anonymous';
    }
}
