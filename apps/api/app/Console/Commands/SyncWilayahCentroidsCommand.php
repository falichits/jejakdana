<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Shared\Support\CacheVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncWilayahCentroidsCommand extends Command
{
    protected $signature = 'jejakdana:sync-wilayah-centroids
                            {--skip-villages : Skip re-anchoring desa/kelurahan centroids around their real parent kecamatan}';

    protected $description = 'Sync real geographic centroids for all Indonesian provinces, regencies, and districts from official CSV, and re-anchor villages inside their real kecamatan.';

    public function handle(): int
    {
        $csvPath = database_path('data/wilayah/wilayah_centroids.csv');
        if (! is_file($csvPath)) {
            $this->error("Centroid CSV not found: {$csvPath}");

            return self::FAILURE;
        }

        $byKode = [];
        $byParentAndName = [];

        $handle = fopen($csvPath, 'rb');
        if ($handle === false) {
            $this->error("Unable to open {$csvPath}");

            return self::FAILURE;
        }

        // Skip header
        fgetcsv($handle);
        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) < 4) {
                continue;
            }
            $kode = trim((string) $row[0]);
            $nama = trim((string) $row[1]);
            $lat = (float) $row[2];
            $lng = (float) $row[3];

            if ($kode === '' || $lat < -12.0 || $lat > 7.5 || $lng < 94.0 || $lng > 142.5) {
                continue;
            }

            $byKode[$kode] = [$lng, $lat];

            $parentKode = match (strlen($kode)) {
                2 => '00',
                4 => substr($kode, 0, 2),
                6 => substr($kode, 0, 4),
                default => '',
            };
            if ($parentKode !== '') {
                $norm = $this->normalizeName($nama);
                $byParentAndName[$parentKode.'|'.$norm] = [$lng, $lat];
            }
        }
        fclose($handle);

        $this->info('Loaded '.count($byKode).' official centroids from CSV.');

        $wilayahRows = DB::select(
            "SELECT w.id, w.kode_bps, w.nama, w.tipe, p.kode_bps AS parent_kode
             FROM wilayah w
             LEFT JOIN wilayah p ON p.id = w.parent_id
             WHERE w.tipe IN ('provinsi', 'kabupaten', 'kecamatan')
             ORDER BY w.kode_bps"
        );

        $updates = [];
        $matchedExact = 0;
        $matchedFallback = 0;
        $unmatched = 0;

        foreach ($wilayahRows as $row) {
            $kode = (string) $row->kode_bps;
            $coords = $byKode[$kode] ?? null;

            if ($coords !== null) {
                $matchedExact++;
            } else {
                $parentKode = (string) ($row->parent_kode ?? '');
                $key = $parentKode.'|'.$this->normalizeName((string) $row->nama);
                $coords = $byParentAndName[$key] ?? null;
                if ($coords !== null) {
                    $matchedFallback++;
                } else {
                    $unmatched++;

                    continue;
                }
            }

            $updates[] = [(int) $row->id, $coords[0], $coords[1]];
        }

        $this->info("Matched: exact={$matchedExact}, name-fallback={$matchedFallback}, unmatched={$unmatched}.");

        foreach (array_chunk($updates, 500) as $chunk) {
            $valuesSql = implode(',', array_map(
                static fn (array $item): string => sprintf('(%d, %.6F, %.6F)', $item[0], $item[1], $item[2]),
                $chunk,
            ));

            DB::statement(
                "UPDATE wilayah AS w
                 SET centroid = ST_SetSRID(ST_MakePoint(v.lng, v.lat), 4326),
                     updated_at = NOW()
                 FROM (VALUES {$valuesSql}) AS v(id, lng, lat)
                 WHERE w.id = v.id"
            );
        }

        $this->info('Updated '.count($updates).' provinsi/kabupaten/kecamatan centroids.');

        if (! $this->option('skip-villages')) {
            $this->info('Re-anchoring desa/kelurahan centroids tightly inside their real parent kecamatan...');
            $affectedVillages = DB::affectingStatement(
                "WITH ranked AS (
                    SELECT
                        d.id,
                        ST_X(k.centroid) AS base_lng,
                        ST_Y(k.centroid) AS base_lat,
                        ROW_NUMBER() OVER (PARTITION BY d.parent_id ORDER BY d.kode_bps) AS rn
                    FROM wilayah d
                    INNER JOIN wilayah k ON k.id = d.parent_id
                    WHERE d.tipe IN ('desa', 'kelurahan')
                      AND k.centroid IS NOT NULL
                )
                UPDATE wilayah AS w
                SET centroid = ST_SetSRID(
                    ST_MakePoint(
                        ROUND((r.base_lng + ((0.002 + (SQRT(r.rn) * 0.0018)) * COS(r.rn * 2.399963)))::numeric, 6)::double precision,
                        ROUND((r.base_lat + ((0.002 + (SQRT(r.rn) * 0.0018)) * SIN(r.rn * 2.399963) * 0.85))::numeric, 6)::double precision
                    ),
                    4326
                ),
                updated_at = NOW()
                FROM ranked r
                WHERE w.id = r.id"
            );
            $this->info("Re-anchored {$affectedVillages} desa/kelurahan centroids.");
        }

        CacheVersion::bump('wilayah');
        $this->info('Bumped wilayah cache version.');

        return self::SUCCESS;
    }

    private function normalizeName(string $name): string
    {
        $clean = strtolower(trim($name));
        $clean = preg_replace('/^(kabupaten|kab\.?|kota|kecamatan|kec\.?)\s+/i', '', $clean) ?? $clean;
        $clean = preg_replace('/[^a-z0-9]+/', '', $clean) ?? $clean;

        return $clean;
    }
}
