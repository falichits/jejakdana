<?php

declare(strict_types=1);

namespace App\Jobs\Pipeline;

use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use App\Jobs\Pipeline\Concerns\HandlesPipelineSourceExecution;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class FetchArchiveJob implements ShouldQueue
{
    use HandlesPipelineSourceExecution;
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public int $timeout = 120;

    public function __construct(
        public int $pipelineSourceId,
        public string $detailUrl,
    ) {
        $this->onQueue('pipeline');
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['pipeline', 'fetch', 'source:'.$this->pipelineSourceId];
    }

    public function handle(
        CircuitBreaker $circuitBreaker,
        RobotsChecker $robotsChecker,
        SafeHttpClient $httpClient,
        ArchiveStorageService $archiveStorage,
    ): void {
        $source = PipelineSource::query()->findOrFail($this->pipelineSourceId);
        $run = $this->startPipelineRun($source, 'fetch');

        $this->guardFetchSource($source, $this->detailUrl, $run, $circuitBreaker, $robotsChecker);

        try {
            $response = $httpClient->get($this->detailUrl, $source->kode);
        } catch (UnsafeUrlException $e) {
            $this->failNonRetryably($run, $e);
        } catch (Throwable $e) {
            $this->recordTransientFailure($source, $run, $circuitBreaker, $e);
        }

        $botSignal = $this->detectBotBlockSignal($response['status'], $response['body'], $response['cf_mitigated'] ?? '');
        if ($botSignal !== null) {
            $this->recordTransientFailure(
                $source,
                $run,
                $circuitBreaker,
                new RuntimeException("Bot/WAF signal ({$botSignal}) while fetching detail [{$this->detailUrl}]."),
                isBotBlock: true
            );
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $this->recordTransientFailure(
                $source,
                $run,
                $circuitBreaker,
                new RuntimeException("Unexpected HTTP {$response['status']} while fetching detail [{$this->detailUrl}].")
            );
        }

        try {
            $archive = $archiveStorage->store($source->kode, 'html', $response['body']);
        } catch (Throwable $e) {
            $this->failPipelineRun($run, $e->getMessage());

            throw $e;
        }

        $circuitBreaker->recordSuccess($source);
        $this->completePipelineRun($run, 'success', 1, 0, 0);

        $canonicalSourceUrl = $response['final_url'] !== '' ? $response['final_url'] : $this->detailUrl;
        ParseNormalizeJob::dispatch($source->id, $archive['object_key'], $canonicalSourceUrl);
    }
}
