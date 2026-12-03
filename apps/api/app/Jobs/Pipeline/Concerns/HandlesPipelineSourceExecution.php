<?php

declare(strict_types=1);

namespace App\Jobs\Pipeline\Concerns;

use App\Domain\Pipeline\Exceptions\CircuitOpenException;
use App\Domain\Pipeline\Exceptions\RobotsDisallowedException;
use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use App\Domain\Pipeline\Models\PipelineRun;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

trait HandlesPipelineSourceExecution
{
    /**
     * @var list<string>
     */
    private const BOT_BLOCK_MARKERS = [
        'cloudflare',
        'cf-chl',
        'cf-mitigated',
        'just a moment',
        'attention required',
        'g-recaptcha',
        'hcaptcha',
        'turnstile',
        'captcha',
        'incapsula',
        'ddos-guard',
        'mod_security',
        'access denied',
    ];

    protected function startPipelineRun(PipelineSource $source, string $stage): PipelineRun
    {
        return PipelineRun::create([
            'source_id' => $source->id,
            'stage' => $stage,
            'status' => 'running',
            'fetched_count' => 0,
            'parsed_count' => 0,
            'changed_count' => 0,
            'started_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    protected function completePipelineRun(
        PipelineRun $run,
        string $status,
        int $fetchedCount,
        int $parsedCount,
        int $changedCount,
        ?string $errorSummary = null,
    ): void {
        $run->fill([
            'status' => $status,
            'fetched_count' => $fetchedCount,
            'parsed_count' => $parsedCount,
            'changed_count' => $changedCount,
            'error_summary' => $errorSummary !== null ? Str::limit($errorSummary, 1000) : null,
            'finished_at' => CarbonImmutable::now('UTC'),
        ]);
        $run->save();
    }

    protected function failPipelineRun(PipelineRun $run, string $errorSummary): void
    {
        $this->completePipelineRun(
            $run,
            'failed',
            (int) $run->fetched_count,
            (int) $run->parsed_count,
            (int) $run->changed_count,
            $errorSummary
        );
    }

    protected function guardFetchSource(
        PipelineSource $source,
        string $targetUrl,
        PipelineRun $run,
        CircuitBreaker $circuitBreaker,
        RobotsChecker $robotsChecker,
    ): void {
        try {
            $circuitBreaker->assertClosed($source);
        } catch (CircuitOpenException $e) {
            $this->failNonRetryably($run, $e);
        }

        try {
            $robotsCheck = $robotsChecker->check($targetUrl);
        } catch (UnsafeUrlException $e) {
            $this->failNonRetryably($run, $e);
        }

        if (! $robotsCheck['allowed']) {
            if ($robotsCheck['reason'] === 'blocked_or_error') {
                $this->recordTransientFailure(
                    $source,
                    $run,
                    $circuitBreaker,
                    new RuntimeException("Transient error or bot block while verifying robots.txt for [{$targetUrl}].")
                );
            }

            $source->robots_allowed = false;
            $source->robots_checked_at = CarbonImmutable::now('UTC');
            $source->status = StatusSumberPipeline::RobotsDisallow;
            $source->save();

            $this->failNonRetryably(
                $run,
                new RobotsDisallowedException("Crawling disallowed by robots.txt for [{$targetUrl}].")
            );
        }

        $source->robots_allowed = true;
        $source->robots_checked_at = CarbonImmutable::now('UTC');
        $source->save();
    }

    protected function detectBotBlockSignal(int $status, string $body): ?string
    {
        if (in_array($status, [403, 429], true)) {
            return "HTTP {$status}";
        }

        $lower = strtolower($body);
        foreach (self::BOT_BLOCK_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return "marker '{$marker}' (HTTP {$status})";
            }
        }

        return null;
    }

    protected function failNonRetryably(PipelineRun $run, Throwable $exception): never
    {
        $this->failPipelineRun($run, $exception->getMessage());

        if ($this->job !== null) {
            $this->fail($exception);
        }

        throw $exception;
    }

    protected function recordTransientFailure(
        PipelineSource $source,
        PipelineRun $run,
        CircuitBreaker $circuitBreaker,
        Throwable $exception,
        bool $isBotBlock = false,
    ): never {
        $circuitBreaker->recordFailure($source);

        if ($isBotBlock) {
            $source->status = StatusSumberPipeline::DiblokirBot;
            $source->save();
        }

        $this->failPipelineRun($run, $exception->getMessage());

        throw $exception;
    }
}
