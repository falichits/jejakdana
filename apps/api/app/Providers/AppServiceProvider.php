<?php

namespace App\Providers;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Services\NativeDnsResolver;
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
        //
    }
}
