<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pipeline\Models\PipelineRun;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Pipeline\Services\PaketNormalizer;
use App\Domain\Pipeline\Services\PaketPersistenceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class ImportCsvCommand extends Command
{
    protected $signature = 'jejakdana:import-csv
        {--source= : Pipeline source code (e.g. lpse_surabaya)}
        {--file= : Path to the CSV file to import}';

    protected $description = 'Archive and import LPSE procurement data from a fallback CSV file';

    public function handle(
        ArchiveStorageService $archiveStorage,
        PaketNormalizer $normalizer,
        PaketPersistenceService $persistence,
        BelanjaAggregationService $aggregationService,
        AuditLogger $auditLogger,
    ): int {
        $sourceKode = trim((string) ($this->option('source') ?? ''));
        $rawFilePath = (string) ($this->option('file') ?? '');

        if ($sourceKode === '') {
            $this->error('[FAIL] Missing required --source option.');

            return self::FAILURE;
        }

        $source = PipelineSource::query()->where('kode', $sourceKode)->first();
        if ($source === null) {
            $this->error(sprintf('[FAIL] Unknown pipeline source [%s].', $sourceKode));

            return self::FAILURE;
        }

        $validatedPath = $this->resolveValidatedCsvPath($rawFilePath);
        if ($validatedPath === null) {
            $this->error('[FAIL] Invalid --file path: must resolve to a readable regular .csv file.');

            return self::FAILURE;
        }

        $rawContent = @file_get_contents($validatedPath);
        if ($rawContent === false) {
            $this->error('[FAIL] Unable to read validated CSV file bytes.');

            return self::FAILURE;
        }

        $run = PipelineRun::create([
            'source_id' => $source->id,
            'stage' => 'import_csv',
            'status' => 'running',
            'fetched_count' => 0,
            'parsed_count' => 0,
            'changed_count' => 0,
            'started_at' => CarbonImmutable::now('UTC'),
        ]);

        try {
            $archive = $archiveStorage->store($source->kode, 'csv', $rawContent);
        } catch (Throwable $e) {
            $sanitizedError = $this->sanitizeErrorMessage($e);
            $this->finalizeRun($run, 'failed', 0, 0, 0, $sanitizedError);
            $this->error(sprintf('[FAIL] Failed to archive CSV payload before parsing: %s', $sanitizedError));

            return self::FAILURE;
        }

        $rawArchiveKey = $archive['object_key'];

        $stats = $this->processCsvContent(
            $rawContent,
            $source->kode,
            $rawArchiveKey,
            $normalizer,
            $persistence
        );

        $status = match (true) {
            $stats['parsed_count'] === 0 => 'failed',
            $stats['error_count'] > 0 => 'partial',
            default => 'success',
        };

        $errorSummary = $stats['errors'] !== []
            ? Str::limit(implode(' | ', $stats['errors']), 1000)
            : null;

        $this->finalizeRun(
            $run,
            $status,
            $stats['fetched_count'],
            $stats['parsed_count'],
            $stats['changed_count'],
            $errorSummary
        );

        if ($stats['parsed_count'] > 0) {
            $aggregationService->refreshWilayahSummary();
        }

        $auditLogger->record(
            'system',
            'pipeline',
            'import_csv',
            'pipeline_source',
            (string) $source->id,
            [
                'source_kode' => $source->kode,
                'pipeline_run_id' => $run->id,
                'archive_key' => $rawArchiveKey,
                'archive_sha256' => $archive['hash_sha256'],
                'archive_size_bytes' => $archive['size_bytes'],
                'status' => $status,
                'fetched_count' => $stats['fetched_count'],
                'parsed_count' => $stats['parsed_count'],
                'changed_count' => $stats['changed_count'],
                'error_count' => $stats['error_count'],
            ]
        );

        $summaryLine = sprintf(
            'source=%s status=%s fetched=%d parsed=%d changed=%d errors=%d archive=%s',
            $source->kode,
            $status,
            $stats['fetched_count'],
            $stats['parsed_count'],
            $stats['changed_count'],
            $stats['error_count'],
            $rawArchiveKey
        );

        if ($status === 'failed') {
            $this->error('[FAIL] CSV import failed: '.$summaryLine);

            return self::FAILURE;
        }

        if ($status === 'partial') {
            $this->warn('[WARN] CSV import completed with partial errors: '.$summaryLine);

            return self::SUCCESS;
        }

        $this->info('[OK] CSV import completed: '.$summaryLine);

        return self::SUCCESS;
    }

    private function resolveValidatedCsvPath(string $rawPath): ?string
    {
        $trimmed = trim($rawPath);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }

        $realPath = realpath($trimmed);
        if ($realPath === false && ! $this->isAbsolutePath($trimmed)) {
            $realPath = realpath(base_path($trimmed));
        }

        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        if (strtolower(pathinfo($realPath, PATHINFO_EXTENSION)) !== 'csv') {
            return null;
        }

        return $realPath;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * Parse archived CSV bytes into normalized packages with per-row fault isolation.
     *
     * @return array{fetched_count: int, parsed_count: int, changed_count: int, error_count: int, errors: list<string>}
     */
    private function processCsvContent(
        string $rawContent,
        string $sourceKode,
        string $rawArchiveKey,
        PaketNormalizer $normalizer,
        PaketPersistenceService $persistence,
    ): array {
        $parseContent = str_starts_with($rawContent, "\xEF\xBB\xBF")
            ? substr($rawContent, 3)
            : $rawContent;

        if (trim($parseContent) === '') {
            return [
                'fetched_count' => 0,
                'parsed_count' => 0,
                'changed_count' => 0,
                'error_count' => 1,
                'errors' => ['CSV file is empty.'],
            ];
        }

        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return [
                'fetched_count' => 0,
                'parsed_count' => 0,
                'changed_count' => 0,
                'error_count' => 1,
                'errors' => ['Unable to open temporary stream for CSV parsing.'],
            ];
        }

        try {
            fwrite($stream, $parseContent);
            rewind($stream);

            $firstLine = fgets($stream);
            $delimiter = (is_string($firstLine) && ! str_contains($firstLine, ',') && str_contains($firstLine, ';'))
                ? ';'
                : ',';
            rewind($stream);

            $headerRow = fgetcsv($stream, 0, $delimiter, '"', '');
            if (! is_array($headerRow) || $headerRow === [null]) {
                return [
                    'fetched_count' => 0,
                    'parsed_count' => 0,
                    'changed_count' => 0,
                    'error_count' => 1,
                    'errors' => ['CSV file is missing a header row.'],
                ];
            }

            $headers = array_map(
                static fn (?string $column): string => mb_strtolower(trim((string) $column)),
                $headerRow
            );

            if ($headers === [] || count(array_filter($headers, static fn (string $col): bool => $col !== '')) === 0) {
                return [
                    'fetched_count' => 0,
                    'parsed_count' => 0,
                    'changed_count' => 0,
                    'error_count' => 1,
                    'errors' => ['CSV header row contains no valid column names.'],
                ];
            }

            $fetchedCount = 0;
            $parsedCount = 0;
            $changedCount = 0;
            $errorCount = 0;
            $errors = [];
            $lineNumber = 1;

            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $lineNumber++;

                if ($this->isBlankCsvRow($row)) {
                    continue;
                }

                $fetchedCount++;

                try {
                    if (count($row) !== count($headers)) {
                        throw new InvalidArgumentException(sprintf(
                            'Column count mismatch (expected %d, got %d).',
                            count($headers),
                            count($row)
                        ));
                    }

                    $rawRecord = array_combine($headers, $row);
                    $normalized = $normalizer->normalize($rawRecord, $sourceKode);
                    $result = $persistence->upsertWithSnapshot($normalized, $rawArchiveKey);

                    $parsedCount++;
                    if ($result['created'] || $result['snapshot_created']) {
                        $changedCount++;
                    }
                } catch (Throwable $e) {
                    $errorCount++;
                    $sanitizedMessage = $this->sanitizeErrorMessage($e);
                    $errorEntry = sprintf('Row %d: %s', $lineNumber, $sanitizedMessage);
                    $errors[] = $errorEntry;

                    Log::warning('CSV row import failed', [
                        'source' => $sourceKode,
                        'row' => $lineNumber,
                        'error' => $sanitizedMessage,
                    ]);
                }
            }

            if ($fetchedCount === 0) {
                $errors[] = 'CSV file contains no data rows.';
                $errorCount++;
            }

            return [
                'fetched_count' => $fetchedCount,
                'parsed_count' => $parsedCount,
                'changed_count' => $changedCount,
                'error_count' => $errorCount,
                'errors' => $errors,
            ];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  list<?string>  $row
     */
    private function isBlankCsvRow(array $row): bool
    {
        if ($row === [null]) {
            return true;
        }

        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function finalizeRun(
        PipelineRun $run,
        string $status,
        int $fetchedCount,
        int $parsedCount,
        int $changedCount,
        ?string $errorSummary,
    ): void {
        $run->fill([
            'status' => $status,
            'fetched_count' => $fetchedCount,
            'parsed_count' => $parsedCount,
            'changed_count' => $changedCount,
            'error_summary' => $errorSummary,
            'finished_at' => CarbonImmutable::now('UTC'),
        ]);
        $run->save();
    }

    private function sanitizeErrorMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        if (str_contains($message, ' (Connection:')) {
            $message = (string) strstr($message, ' (Connection:', true);
        }

        $redacted = preg_replace('/\b\d{2}\.?\d{3}\.?\d{3}\.?\d-?\d{3}\.?\d{3}\b/', '[REDACTED_NPWP]', $message) ?? $message;

        return Str::limit(trim($redacted), 200);
    }
}
