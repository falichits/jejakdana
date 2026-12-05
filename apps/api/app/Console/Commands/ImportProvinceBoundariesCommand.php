<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Shared\Support\CacheVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImportProvinceBoundariesCommand extends Command
{
    protected $signature = 'jejakdana:import-province-boundaries
        {--file= : Path to a 38-province GeoJSON file (defaults to storage/app/reference/indonesia-provinces-38.geojson)}
        {--source-url= : Source URL recorded for provenance}
        {--dry-run : Validate and report without writing geometry}';

    protected $description = 'Load official-derived province boundaries and centroids into the wilayah table';

    private const DEFAULT_SOURCE_URL = 'https://raw.githubusercontent.com/AlfianAliM/Indonesia-GeoJSON/master/provinsi.geojson';

    public function handle(): int
    {
        $path = $this->option('file');
        $path = is_string($path) && trim($path) !== ''
            ? trim($path)
            : storage_path('app/reference/indonesia-provinces-38.geojson');

        if (! is_file($path)) {
            $this->error("GeoJSON file not found: {$path}");

            return self::FAILURE;
        }

        $sourceUrl = $this->option('source-url');
        $sourceUrl = is_string($sourceUrl) && trim($sourceUrl) !== '' ? trim($sourceUrl) : self::DEFAULT_SOURCE_URL;

        try {
            $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->error('Unable to read GeoJSON: '.$e->getMessage());

            return self::FAILURE;
        }

        $features = is_array($payload['features'] ?? null) ? $payload['features'] : [];
        if ($features === []) {
            $this->error('GeoJSON contains no features.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $seen = [];
        $updated = 0;
        $skipped = [];

        DB::beginTransaction();

        try {
            foreach ($features as $feature) {
                $code = (string) ($feature['properties']['code'] ?? '');
                $longitude = $feature['properties']['longitude'] ?? null;
                $latitude = $feature['properties']['latitude'] ?? null;
                $geometry = $feature['geometry'] ?? null;

                if ($code === '' || ! is_array($geometry) || $longitude === null || $latitude === null) {
                    $skipped[] = $code !== '' ? $code : '(tanpa kode)';

                    continue;
                }

                if (isset($seen[$code])) {
                    throw new RuntimeException("Duplicate province code in source: {$code}");
                }
                $seen[$code] = true;

                $regionId = DB::table('wilayah')
                    ->where('kode_bps', $code)
                    ->where('tipe', 'provinsi')
                    ->value('id');

                if ($regionId === null) {
                    $skipped[] = $code;

                    continue;
                }

                if ($dryRun) {
                    $updated++;

                    continue;
                }

                DB::statement(
                    <<<'SQL'
                        UPDATE wilayah
                        SET geom = ST_Multi(ST_GeomFromGeoJSON(?)),
                            centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326),
                            updated_at = NOW()
                        WHERE id = ?
                    SQL,
                    [json_encode($geometry, JSON_THROW_ON_ERROR), (float) $longitude, (float) $latitude, $regionId]
                );

                $updated++;
            }

            if ($dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Import failed, rolled back: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s %d province geometries from %s',
            $dryRun ? '[DRY RUN] Validated' : '[OK] Imported',
            $updated,
            $sourceUrl,
        ));

        if (! $dryRun) {
            CacheVersion::bump('wilayah');
        }

        if ($skipped !== []) {
            $this->warn('Skipped codes (not present as provinsi in wilayah): '.implode(', ', $skipped));
        }

        if ($updated !== 38) {
            $this->warn(sprintf('Expected 38 provinces, applied %d.', $updated));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
