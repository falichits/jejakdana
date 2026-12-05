<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Pipeline\Services\RupiahParser;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ImportShbjCsvCommand extends Command
{
    protected $signature = 'jejakdana:import-shbj
        {--wilayah= : Wilayah BPS code for this reference price list}
        {--tahun= : Reference year}
        {--source-url= : Public URL of the official reference document}
        {--file= : Path to the CSV file}
        {--jenis-acuan=shbj_daerah : Reference kind (shbj_daerah or e_katalog)}';

    protected $description = 'Import regional SHBJ reference prices from a sourced CSV';

    public function handle(ArchiveStorageService $archiveStorage, AuditLogger $auditLogger): int
    {
        $wilayahKode = trim((string) $this->option('wilayah'));
        $tahun = filter_var($this->option('tahun'), FILTER_VALIDATE_INT);
        $sourceUrl = trim((string) $this->option('source-url'));
        $file = trim((string) $this->option('file'));
        $jenisAcuan = trim((string) $this->option('jenis-acuan'));

        if ($wilayahKode === '' || $tahun === false || $tahun < 2000 || $tahun > 2100) {
            $this->error('[FAIL] Provide --wilayah and --tahun between 2000 and 2100.');

            return self::FAILURE;
        }

        if ($jenisAcuan !== 'shbj_daerah') {
            $this->error('[FAIL] --jenis-acuan must be shbj_daerah.');

            return self::FAILURE;
        }

        if (! filter_var($sourceUrl, FILTER_VALIDATE_URL)
            || ! in_array(strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME)), ['https', 'http'], true)
            || parse_url($sourceUrl, PHP_URL_HOST) === null) {
            $this->error('[FAIL] --source-url must be a public HTTP(S) document URL.');

            return self::FAILURE;
        }

        $wilayah = Wilayah::query()->where('kode_bps', $wilayahKode)->first();
        if ($wilayah === null) {
            $this->error('[FAIL] Unknown wilayah BPS code.');

            return self::FAILURE;
        }

        $validatedPath = $this->resolveCsvPath($file);
        if ($validatedPath === null) {
            $this->error('[FAIL] Invalid --file path: expected a readable regular .csv file.');

            return self::FAILURE;
        }

        $fileSize = filesize($validatedPath);
        if ($fileSize === false || $fileSize === 0 || $fileSize > 50 * 1024 * 1024) {
            $this->error('[FAIL] CSV must be non-empty and no larger than 50 MiB.');

            return self::FAILURE;
        }

        $content = @file_get_contents($validatedPath);
        if (! is_string($content) || trim($content) === '') {
            $this->error('[FAIL] CSV file is empty or unreadable.');

            return self::FAILURE;
        }

        if (! $this->hasRequiredHeader($content)) {
            $this->error('[FAIL] CSV must include kode, uraian, satuan, and harga columns.');

            return self::FAILURE;
        }

        try {
            $archive = $archiveStorage->store('shbj_'.$wilayahKode, 'csv', $content);
        } catch (Throwable $exception) {
            $this->error('[FAIL] Failed to archive source CSV before import: '.Str::limit($exception->getMessage(), 180));

            return self::FAILURE;
        }

        $stats = $this->importRows($content, (int) $wilayah->id, (int) $tahun, $jenisAcuan, $sourceUrl);

        if ($stats['imported'] > 0) {
            $auditLogger->record(
                'system',
                'shbj_import',
                'import_shbj_csv',
                'wilayah',
                (string) $wilayah->id,
                [
                    'wilayah_kode' => (string) $wilayah->kode_bps,
                    'tahun' => (int) $tahun,
                    'jenis_acuan' => $jenisAcuan,
                    'source_url' => $sourceUrl,
                    'archive_key' => $archive['object_key'],
                    'archive_sha256' => $archive['hash_sha256'],
                    'imported_count' => $stats['imported'],
                    'error_count' => $stats['errors'],
                ],
            );
        }

        $summary = sprintf(
            'wilayah=%s tahun=%d kind=%s imported=%d skipped=%d archive=%s',
            $wilayahKode,
            $tahun,
            $jenisAcuan,
            $stats['imported'],
            $stats['errors'],
            $archive['object_key'],
        );

        if ($stats['imported'] === 0) {
            $this->error('[FAIL] No valid positive-price reference rows found: '.$summary);

            return self::FAILURE;
        }

        if ($stats['errors'] > 0) {
            $this->warn('[WARN] Imported valid rows; invalid rows were skipped: '.$summary);

            return self::SUCCESS;
        }

        $this->info('[OK] Reference prices imported: '.$summary);

        return self::SUCCESS;
    }

    private function resolveCsvPath(string $rawPath): ?string
    {
        if ($rawPath === '' || str_contains($rawPath, "\0")) {
            return null;
        }

        $path = realpath($rawPath);
        if ($path === false && ! str_starts_with($rawPath, '/') && preg_match('/^[A-Za-z]:[\\\\/]/', $rawPath) !== 1) {
            $path = realpath(base_path($rawPath));
        }

        return $path !== false
            && is_file($path)
            && is_readable($path)
            && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv'
                ? $path
                : null;
    }

    private function hasRequiredHeader(string $content): bool
    {
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $firstLine = strtok($content, "\r\n");
        $delimiter = is_string($firstLine) && ! str_contains($firstLine, ',') && str_contains($firstLine, ';') ? ';' : ',';
        $header = str_getcsv((string) $firstLine, $delimiter, '"', '');
        $headers = array_map(static fn (?string $value): string => mb_strtolower(trim((string) $value)), $header);

        foreach (['kode', 'uraian', 'satuan', 'harga'] as $required) {
            if (! in_array($required, $headers, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{imported: int, errors: int}
     */
    private function importRows(string $content, int $wilayahId, int $tahun, string $jenisAcuan, string $sourceUrl): array
    {
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return ['imported' => 0, 'errors' => 1];
        }

        try {
            fwrite($stream, $content);
            rewind($stream);
            $firstLine = fgets($stream);
            $delimiter = is_string($firstLine) && ! str_contains($firstLine, ',') && str_contains($firstLine, ';') ? ';' : ',';
            rewind($stream);
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if (! is_array($header)) {
                return ['imported' => 0, 'errors' => 1];
            }

            $headers = array_map(static fn (?string $value): string => mb_strtolower(trim((string) $value)), $header);
            foreach (['kode', 'uraian', 'satuan', 'harga'] as $required) {
                if (! in_array($required, $headers, true)) {
                    $this->error('[FAIL] Missing required CSV column: '.$required);

                    return ['imported' => 0, 'errors' => 1];
                }
            }

            $index = array_flip($headers);
            $imported = 0;
            $errors = 0;
            $now = now();

            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($row === [null] || count(array_filter($row, static fn ($cell): bool => trim((string) $cell) !== '')) === 0) {
                    continue;
                }

                $description = trim((string) ($row[$index['uraian']] ?? ''));
                $unit = trim((string) ($row[$index['satuan']] ?? ''));
                $price = RupiahParser::parse((string) ($row[$index['harga']] ?? ''));
                $code = trim((string) ($row[$index['kode']] ?? ''));

                if ($description === '' || $unit === '' || strlen($unit) > 30 || $price === null || bccomp($price, '0', 2) <= 0) {
                    $errors++;

                    continue;
                }

                $normalized = $this->normalizeDescription($description);
                $rowKode = $code !== '' ? $code : null;
                $key = $rowKode !== null
                    ? ['wilayah_id', 'tahun', 'jenis_acuan', 'kode', 'satuan']
                    : ['wilayah_id', 'tahun', 'jenis_acuan', 'uraian_normalized', 'satuan'];

                $record = [
                    'wilayah_id' => $wilayahId,
                    'tahun' => $tahun,
                    'kode' => $rowKode,
                    'uraian' => $description,
                    'uraian_normalized' => $normalized,
                    'satuan' => $unit,
                    'harga' => $price,
                    'jenis_acuan' => $jenisAcuan,
                    'sumber_url' => $sourceUrl,
                    'diambil_pada' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                DB::transaction(function () use ($record, $wilayahId, $tahun, $jenisAcuan, $rowKode, $normalized, $unit): void {
                    $naturalKey = implode('|', [$wilayahId, $tahun, $jenisAcuan, $rowKode ?? $normalized, $unit]);
                    DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$naturalKey]);

                    $existing = DB::table('harga_acuan')
                        ->where('wilayah_id', $wilayahId)
                        ->where('tahun', $tahun)
                        ->where('jenis_acuan', $jenisAcuan)
                        ->where('satuan', $unit)
                        ->when(
                            $rowKode !== null,
                            static fn ($query) => $query->where('kode', $rowKode),
                            static fn ($query) => $query->whereNull('kode')->where('uraian_normalized', $normalized),
                        )
                        ->orderBy('id')
                        ->first(['id']);

                    if ($existing !== null) {
                        unset($record['created_at']);
                        DB::table('harga_acuan')->where('id', $existing->id)->update($record);

                        return;
                    }

                    DB::table('harga_acuan')->insert($record);
                });
                $imported++;
            }

            return ['imported' => $imported, 'errors' => $errors];
        } finally {
            fclose($stream);
        }
    }

    private function normalizeDescription(string $description): string
    {
        $normalized = Str::ascii(mb_strtolower($description));
        $normalized = preg_replace('/[^a-z0-9]+/u', ' ', $normalized) ?? $normalized;

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    }
}
