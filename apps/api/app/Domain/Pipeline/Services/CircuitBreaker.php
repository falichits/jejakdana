<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Pipeline\Exceptions\CircuitOpenException;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use Carbon\CarbonImmutable;

class CircuitBreaker
{
    /**
     * Assert that the source's circuit breaker is closed (or cooldown has elapsed).
     *
     * @throws CircuitOpenException
     */
    public function assertClosed(PipelineSource $source): void
    {
        if ($source->circuit_open_until !== null && $source->circuit_open_until->isFuture()) {
            throw new CircuitOpenException(sprintf(
                'Circuit breaker is open for source [%s] until %s.',
                $source->kode,
                $source->circuit_open_until->toIso8601String()
            ));
        }
    }

    /**
     * Reset consecutive failures and re-mark the source as active on a successful fetch.
     */
    public function recordSuccess(PipelineSource $source): void
    {
        $source->consecutive_failures = 0;
        $source->circuit_open_until = null;
        $source->last_success_at = CarbonImmutable::now();
        $source->status = StatusSumberPipeline::Aktif;
        $source->save();
    }

    /**
     * Increment consecutive failures and open the circuit when the configured threshold is reached.
     */
    public function recordFailure(PipelineSource $source): void
    {
        $threshold = max(1, (int) config('jejakdana.circuit_failure_threshold', 3));
        $cooldownSeconds = max(1, (int) config('jejakdana.circuit_cooldown_seconds', 3600));

        $failures = ((int) $source->consecutive_failures) + 1;
        $source->consecutive_failures = $failures;

        if ($failures >= $threshold) {
            $source->circuit_open_until = CarbonImmutable::now()->addSeconds($cooldownSeconds);
            $source->status = StatusSumberPipeline::ErrorSementara;
        }

        $source->save();
    }
}
