<?php

declare(strict_types=1);

namespace App\Jobs\Pipeline;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\LpseHtmlParser;
use App\Domain\Pipeline\Services\PaketNormalizer;
use App\Domain\Pipeline\Services\PaketPersistenceService;
use App\Jobs\Pipeline\Concerns\HandlesPipelineSourceExecution;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ParseNormalizeJob implements ShouldQueue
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
        public string $rawArchiveKey,
        public string $sourceUrl,
    ) {
        $this->onQueue('pipeline');
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['pipeline', 'parse', 'source:'.$this->pipelineSourceId];
    }

    public function handle(
        LpseHtmlParser $parser,
        PaketNormalizer $normalizer,
        PaketPersistenceService $persistence,
        ?BelanjaAggregationService $aggregationService = null,
        ?AuditLogger $auditLogger = null,
    ): void {
        $source = PipelineSource::query()->findOrFail($this->pipelineSourceId);
        $run = $this->startPipelineRun($source, 'parse');

        if (
            trim($this->rawArchiveKey) === ''
            || str_contains($this->rawArchiveKey, '..')
            || str_contains($this->rawArchiveKey, "\0")
        ) {
            $this->failNonRetryably(
                $run,
                new InvalidArgumentException("Invalid archive key [{$this->rawArchiveKey}].")
            );
        }

        try {
            $disk = Storage::disk('minio_archives');
            if (! $disk->exists($this->rawArchiveKey)) {
                throw new RuntimeException("Archived payload not found in minio_archives at [{$this->rawArchiveKey}].");
            }

            $html = $disk->get($this->rawArchiveKey);
            if (! is_string($html) || trim($html) === '') {
                throw new RuntimeException("Archived payload at [{$this->rawArchiveKey}] is empty or unreadable.");
            }

            $parsed = $parser->parseDetailHtml($html, $this->sourceUrl);
            $normalized = $normalizer->normalize($parsed, $source->kode);
            $result = $persistence->upsertWithSnapshot($normalized, $this->rawArchiveKey);
            $changedCount = ($result['created'] || $result['snapshot_created']) ? 1 : 0;

            if ($changedCount > 0) {
                ($aggregationService ?? app(BelanjaAggregationService::class))->refreshWilayahSummary();
            }

            ($auditLogger ?? app(AuditLogger::class))->record(
                'system',
                'pipeline',
                'parse_paket',
                'paket',
                (string) $result['paket']->id,
                [
                    'source_kode' => $source->kode,
                    'pipeline_run_id' => $run->id,
                    'archive_key' => $this->rawArchiveKey,
                    'created' => $result['created'],
                    'snapshot_created' => $result['snapshot_created'],
                ]
            );

            $this->completePipelineRun($run, 'success', 1, 1, $changedCount);
        } catch (Throwable $e) {
            $this->failPipelineRun($run, $e->getMessage());

            throw $e;
        }
    }
}
