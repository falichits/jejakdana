<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use Illuminate\Support\Facades\Cache;

class HostRateLimiter
{
    private const LOCK_TTL_SECONDS = 15;

    private const TIMESTAMP_TTL_MINUTES = 5;

    /**
     * Enforce a polite per-host request delay (2000-3000ms with +/-40% jitter by default).
     */
    public function throttle(string $host): void
    {
        $normalizedHost = strtolower(trim($host));
        if ($normalizedHost === '') {
            return;
        }

        $delayMs = $this->computeDelayMs();
        $lockKey = "pipeline:rate_limit:lock:{$normalizedHost}";
        $lastKey = "pipeline:rate_limit:last:{$normalizedHost}";

        Cache::lock($lockKey, self::LOCK_TTL_SECONDS)->block(self::LOCK_TTL_SECONDS, function () use ($lastKey, $delayMs): void {
            $lastRequestAtMs = Cache::get($lastKey);
            $nowMs = microtime(true) * 1000.0;

            if (is_numeric($lastRequestAtMs)) {
                $elapsedMs = $nowMs - (float) $lastRequestAtMs;
                if ($elapsedMs < $delayMs) {
                    $sleepUs = (int) round(($delayMs - $elapsedMs) * 1000);
                    if ($sleepUs > 0) {
                        usleep($sleepUs);
                    }
                }
            }

            Cache::put($lastKey, microtime(true) * 1000.0, now()->addMinutes(self::TIMESTAMP_TTL_MINUTES));
        });
    }

    private function computeDelayMs(): int
    {
        $minMs = max(0, (int) config('jejakdana.rate_limit_min_ms', 2000));
        $maxMs = max($minMs, (int) config('jejakdana.rate_limit_max_ms', 3000));
        $jitterPct = max(0, (int) config('jejakdana.rate_limit_jitter_pct', 40));

        $baseMs = random_int($minMs, $maxMs);
        $delta = (int) round($baseMs * ($jitterPct / 100));

        return max(100, $baseMs + random_int(-$delta, $delta));
    }
}
