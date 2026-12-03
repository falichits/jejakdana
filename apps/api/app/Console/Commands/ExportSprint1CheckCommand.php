<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Temuan\Models\Temuan;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\File;

class ExportSprint1CheckCommand extends Command
{
    private const SPRINT1_GATE_MIN_PACKAGES = 40;

    protected $signature = 'jejakdana:export-sprint1-check
        {--output=storage/app/sprint1_check.csv : Output CSV path within storage/}';

    protected $description = 'Export procurement packages with active findings summary to CSV and evaluate Sprint 1 gate readiness';

    public function handle(): int
    {
        $rawOutput = (string) ($this->option('output') ?? 'storage/app/sprint1_check.csv');
        $validatedPath = $this->resolveValidatedCsvPath($rawOutput);

        if ($validatedPath === null) {
            $this->error('[FAIL] Invalid --output path: must resolve to a .csv file inside storage_path().');

            return self::FAILURE;
        }

        File::ensureDirectoryExists(dirname($validatedPath));

        $stream = fopen($validatedPath, 'wb');
        if ($stream === false) {
            $this->error('[FAIL] Unable to open output CSV file for writing.');

            return self::FAILURE;
        }

        $totalPackages = 0;

        try {
            $headers = [
                'kode_paket',
                'tahun',
                'nama',
                'instansi',
                'wilayah',
                'metode',
                'status',
                'pagu',
                'nilai_kontrak',
                'jadwal_selesai',
                'active_findings_count',
                'active_findings_titles',
            ];

            fputcsv($stream, $headers, ',', '"', '');

            Paket::query()
                ->with([
                    'instansi',
                    'wilayah',
                    'temuan' => static function (HasMany $query): void {
                        $query->where('is_active', true)->orderBy('id');
                    },
                ])
                ->chunkById(200, function ($pakets) use ($stream, &$totalPackages): void {
                    foreach ($pakets as $paket) {
                        $totalPackages++;

                        $titles = $paket->temuan
                            ->map(static fn (Temuan $temuan): string => $temuan->judul_netral)
                            ->all();

                        $row = [
                            $this->sanitizeCsvCell((string) $paket->kode_paket),
                            (string) $paket->tahun,
                            $this->sanitizeCsvCell((string) $paket->nama),
                            $this->sanitizeCsvCell((string) ($paket->instansi?->nama ?? '')),
                            $this->sanitizeCsvCell((string) ($paket->wilayah?->nama ?? '')),
                            (string) $paket->metode->value,
                            (string) $paket->status->value,
                            $paket->pagu !== null ? (string) $paket->pagu : '',
                            $paket->nilai_kontrak !== null ? (string) $paket->nilai_kontrak : '',
                            $paket->jadwal_selesai?->format('Y-m-d') ?? '',
                            (string) count($titles),
                            $this->sanitizeCsvCell(implode(' | ', $titles)),
                        ];

                        fputcsv($stream, $row, ',', '"', '');
                    }
                });
        } finally {
            fclose($stream);
        }

        $this->info(sprintf('[OK] Exported %d packages to %s', $totalPackages, $validatedPath));

        if ($totalPackages >= self::SPRINT1_GATE_MIN_PACKAGES) {
            $this->info(sprintf('[PASS] Sprint 1 Gate met (%d >= %d packages)', $totalPackages, self::SPRINT1_GATE_MIN_PACKAGES));
        } else {
            $this->warn(sprintf('[WARN] Below Sprint 1 Gate (%d < %d packages)', $totalPackages, self::SPRINT1_GATE_MIN_PACKAGES));
        }

        return self::SUCCESS;
    }

    private function resolveValidatedCsvPath(string $rawPath): ?string
    {
        $trimmed = trim($rawPath);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }

        if (preg_match('/(^|[\/\\\\])\.\.([\/\\\\]|$)/', $trimmed) === 1) {
            return null;
        }

        if (strtolower(pathinfo($trimmed, PATHINFO_EXTENSION)) !== 'csv' || pathinfo($trimmed, PATHINFO_FILENAME) === '') {
            return null;
        }

        $realStorageRoot = realpath(storage_path());
        if ($realStorageRoot === false || ! is_dir($realStorageRoot)) {
            return null;
        }

        $normalizedInput = str_replace('\\', '/', $trimmed);
        if ($this->isAbsolutePath($trimmed)) {
            $candidate = $trimmed;
        } elseif (str_starts_with($normalizedInput, 'storage/')) {
            $candidate = base_path($normalizedInput);
        } else {
            $candidate = storage_path($normalizedInput);
        }

        $currentDir = dirname($candidate);
        $pendingSegments = [];
        while (! is_dir($currentDir)) {
            $parentDir = dirname($currentDir);
            if ($parentDir === $currentDir) {
                return null;
            }
            $pendingSegments[] = basename($currentDir);
            $currentDir = $parentDir;
        }

        $realExistingDir = realpath($currentDir);
        if ($realExistingDir === false || ! $this->isPathInsideRoot($realExistingDir, $realStorageRoot)) {
            return null;
        }

        $canonicalParent = $realExistingDir;
        foreach (array_reverse($pendingSegments) as $segment) {
            if ($segment === '.' || $segment === '..' || $segment === '') {
                return null;
            }
            $canonicalParent .= DIRECTORY_SEPARATOR.$segment;
        }

        if (is_link($candidate) || is_dir($candidate)) {
            return null;
        }

        $finalPath = $canonicalParent.DIRECTORY_SEPARATOR.basename($candidate);
        if (is_link($finalPath) || is_dir($finalPath)) {
            return null;
        }

        if (file_exists($finalPath)) {
            $realExistingFile = realpath($finalPath);
            if ($realExistingFile === false || ! is_file($realExistingFile) || ! $this->isPathInsideRoot($realExistingFile, $realStorageRoot)) {
                return null;
            }

            return $realExistingFile;
        }

        return $finalPath;
    }

    private function isPathInsideRoot(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root.DIRECTORY_SEPARATOR);
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * Neutralize spreadsheet formula triggers while preserving standard numbers, dates, and regular prose.
     */
    private function sanitizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/^[\t\r ]*[=+\-@]|^[\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
