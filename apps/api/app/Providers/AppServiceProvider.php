<?php

namespace App\Providers;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Services\NativeDnsResolver;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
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
        $this->app->bind(DnsResolverInterface::class, NativeDnsResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api-read', function (Request $request): Limit {
            $configuredLimit = (int) config('jejakdana.api_read_rate_limit', 120);
            $limit = $configuredLimit > 0 ? $configuredLimit : 120;

            return Limit::perMinute($limit)
                ->by((string) ($request->ip() ?? 'unknown'))
                ->response(function (Request $request, array $headers): JsonResponse {
                    return ApiResponse::error(
                        'Terlalu banyak permintaan. Silakan coba lagi sebentar lagi.',
                        429,
                        'RATE_LIMIT_EXCEEDED',
                        [],
                        $headers,
                    );
                });
        });
    }
}
