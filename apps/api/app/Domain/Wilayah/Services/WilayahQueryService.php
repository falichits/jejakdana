<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Services;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Support\Facades\DB;

class WilayahQueryService
{
    /**
     * @var list<string>
     */
    public const VALID_METRICS = [
        'total_pagu',
        'total_paket',
        'temuan_prioritas',
        'pct_dokumen_lengkap',
    ];

    /**
     * @var array<string, float>
     */
    public const ZOOM_TOLERANCES = [
        'nasional' => 0.01,
        'provinsi' => 0.002,
        'kabkota' => 0.0005,
    ];

    public const CATATAN_ANTI_DOUBLE_COUNT = 'Transfer ditampilkan terpisah dan tidak dijumlahkan ke total belanja akhir.';

    public function __construct(
        private readonly BelanjaAggregationService $belanjaAggregationService,
    ) {}

    /**
     * Validate that a BPS region code consists solely of 1-10 ASCII digits.
     */
    public static function isValidKodeBps(string $kodeBps): bool
    {
        return preg_match('/^[0-9]{1,10}\z/', $kodeBps) === 1;
    }

    /**
     * Return the target region ID and all recursive descendant region IDs via PostgreSQL CTE.
     *
     * @return list<int>
     */
    public function descendantIds(string $kodeBps): array
    {
        if (! self::isValidKodeBps($kodeBps)) {
            return [];
        }

        $rows = DB::select(
            <<<'SQL'
                WITH RECURSIVE descendants AS (
                    SELECT id, 0 AS depth
                    FROM wilayah
                    WHERE kode_bps = ?
                    UNION ALL
                    SELECT w.id, d.depth + 1
                    FROM wilayah w
                    INNER JOIN descendants d ON w.parent_id = d.id
                    WHERE d.depth < 10
                )
                SELECT DISTINCT id
                FROM descendants
                ORDER BY id ASC
            SQL,
            [$kodeBps]
        );

        return array_map(static fn (object $row): int => (int) $row->id, $rows);
    }

    /**
     * List direct child regions of a parent BPS code joined with choropleth summary metrics.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>, provenance: array<string, mixed>}|null
     */
    public function listChildren(string $parentKode, int $tahun, string $metric): ?array
    {
        $parent = $this->findWilayahByKode($parentKode);
        if ($parent === null) {
            return null;
        }

        $rows = DB::select(
            <<<'SQL'
                SELECT
                    w.id,
                    w.kode_bps,
                    w.nama,
                    w.tipe,
                    w.populasi,
                    w.kemiskinan_pct,
                    ST_Y(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lat,
                    ST_X(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lng,
                    COALESCE(mv.has_data, FALSE) AS has_data,
                    COALESCE(mv.total_paket, 0) AS total_paket,
                    COALESCE(mv.total_pagu, 0) AS total_pagu,
                    COALESCE(mv.total_kontrak, 0) AS total_kontrak,
                    COALESCE(mv.temuan_prioritas, 0) AS temuan_prioritas,
                    COALESCE(mv.lewat_tenggat_count, 0) AS lewat_tenggat_count,
                    mv.pct_dokumen_lengkap
                FROM wilayah w
                LEFT JOIN mv_wilayah_ringkasan mv
                    ON mv.wilayah_id = w.id
                    AND mv.tahun = ?
                WHERE w.parent_id = ?
                ORDER BY w.kode_bps ASC
            SQL,
            [$tahun, (int) $parent->id]
        );

        $children = array_map(
            fn (object $row): array => $this->formatChildSummary($row),
            $rows
        );

        $hasDataCount = count(array_filter(
            $children,
            static fn (array $child): bool => (bool) $child['has_data']
        ));

        $childIds = array_map(static fn (object $row): int => (int) $row->id, $rows);
        $latestTimestamp = $this->latestPaketTimestamp($childIds, $tahun);

        return [
            'data' => $children,
            'meta' => [
                'parent' => [
                    'kode_bps' => (string) $parent->kode_bps,
                    'nama' => (string) $parent->nama,
                    'tipe' => (string) $parent->tipe,
                ],
                'tahun' => $tahun,
                'metric' => $metric,
                'total' => count($children),
                'has_data_count' => $hasDataCount,
                'choropleth_breaks' => $this->computeChoroplethBreaks($children, $metric),
                'filters_applied' => [
                    'parent' => (string) $parent->kode_bps,
                    'tahun' => $tahun,
                    'metric' => $metric,
                ],
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $latestTimestamp,
                '/metodologi#wilayah-choropleth',
            ),
        ];
    }

    /**
     * Fetch region metadata, ordered breadcrumbs, and summary metrics for a single BPS code.
     *
     * @return array{data: array<string, mixed>, meta: array<string, mixed>, provenance: array<string, mixed>}|null
     */
    public function show(string $kodeBps, int $tahun): ?array
    {
        $region = $this->findWilayahByKode($kodeBps);
        if ($region === null) {
            return null;
        }

        $breadcrumbs = $this->fetchBreadcrumbs((string) $region->kode_bps);

        $summary = DB::selectOne(
            <<<'SQL'
                SELECT
                    has_data,
                    total_paket,
                    total_pagu,
                    total_kontrak,
                    temuan_prioritas,
                    lewat_tenggat_count,
                    pct_dokumen_lengkap
                FROM mv_wilayah_ringkasan
                WHERE wilayah_id = ? AND tahun = ?
                LIMIT 1
            SQL,
            [(int) $region->id, $tahun]
        );

        $childrenCount = (int) DB::table('wilayah')
            ->where('parent_id', (int) $region->id)
            ->count();

        $hasData = (bool) ($summary->has_data ?? false);
        $latestTimestamp = $this->latestPaketTimestamp([(int) $region->id], $tahun);

        return [
            'data' => [
                'kode_bps' => (string) $region->kode_bps,
                'nama' => (string) $region->nama,
                'tipe' => (string) $region->tipe,
                'populasi' => $region->populasi !== null ? (int) $region->populasi : null,
                'kemiskinan_pct' => $region->kemiskinan_pct !== null
                    ? bcadd((string) $region->kemiskinan_pct, '0', 2)
                    : null,
                'centroid' => $this->formatCentroid($region),
                'breadcrumbs' => $breadcrumbs,
                'ringkasan' => [
                    'tahun' => $tahun,
                    'has_data' => $hasData,
                    'total_paket' => (int) ($summary->total_paket ?? 0),
                    'total_pagu' => bcadd((string) ($summary->total_pagu ?? '0'), '0', 2),
                    'total_kontrak' => bcadd((string) ($summary->total_kontrak ?? '0'), '0', 2),
                    'temuan_prioritas' => (int) ($summary->temuan_prioritas ?? 0),
                    'lewat_tenggat_count' => (int) ($summary->lewat_tenggat_count ?? 0),
                    'pct_dokumen_lengkap' => $hasData && $summary?->pct_dokumen_lengkap !== null
                        ? (float) $summary->pct_dokumen_lengkap
                        : null,
                ],
            ],
            'meta' => [
                'tahun' => $tahun,
                'children_count' => $childrenCount,
                'filters_applied' => [
                    'kode_bps' => (string) $region->kode_bps,
                    'tahun' => $tahun,
                ],
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $latestTimestamp,
                '/metodologi#wilayah-choropleth',
            ),
        ];
    }

    /**
     * Build an RFC 7946 GeoJSON FeatureCollection for child regions (or self when leaf) and compute its SHA-256 ETag.
     *
     * @return array{json: string, etag: string}|null
     */
    public function geoJson(string $kodeBps, string $zoom): ?array
    {
        $region = $this->findWilayahByKode($kodeBps);
        if ($region === null) {
            return null;
        }

        $tolerance = self::ZOOM_TOLERANCES[$zoom] ?? self::ZOOM_TOLERANCES['provinsi'];

        $rows = $this->fetchGeoJsonRows('parent_id', (int) $region->id, $tolerance);
        if ($rows === []) {
            $rows = $this->fetchGeoJsonRows('id', (int) $region->id, $tolerance);
        }

        $features = array_map(static function (object $row): array {
            $geometry = $row->geojson_geometry !== null
                ? json_decode((string) $row->geojson_geometry, true, 512, JSON_THROW_ON_ERROR)
                : null;

            return [
                'type' => 'Feature',
                'id' => (string) $row->kode_bps,
                'properties' => [
                    'kode_bps' => (string) $row->kode_bps,
                    'nama' => (string) $row->nama,
                    'tipe' => (string) $row->tipe,
                    'has_polygon' => (bool) $row->has_polygon,
                ],
                'geometry' => $geometry,
            ];
        }, $rows);

        $payload = json_encode([
            'type' => 'FeatureCollection',
            'features' => $features,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return [
            'json' => $payload,
            'etag' => hash('sha256', $payload),
        ];
    }

    /**
     * Return separated layer spending vs transfers using BelanjaAggregationService (v_belanja_unik).
     *
     * @return array{data: array<string, mixed>, meta: array<string, mixed>, provenance: array<string, mixed>}|null
     */
    public function lapisDana(string $kodeBps, int $tahun): ?array
    {
        $region = $this->findWilayahByKode($kodeBps);
        if ($region === null) {
            return null;
        }

        $ringkasan = $this->belanjaAggregationService->ringkasanPerLapis((int) $region->id, $tahun);
        $latestProgramTimestamp = DB::table('program')
            ->where('wilayah_id', (int) $region->id)
            ->where('tahun', $tahun)
            ->max('diambil_pada');

        return [
            'data' => [
                'wilayah' => [
                    'kode_bps' => (string) $region->kode_bps,
                    'nama' => (string) $region->nama,
                    'tipe' => (string) $region->tipe,
                ],
                'tahun' => $tahun,
                'belanja_per_lapis' => $ringkasan['belanja_per_lapis'],
                'transfer_terpisah' => $ringkasan['transfer_terpisah'],
                'catatan_anti_double_count' => self::CATATAN_ANTI_DOUBLE_COUNT,
            ],
            'meta' => [
                'tahun' => $tahun,
                'filters_applied' => [
                    'kode_bps' => (string) $region->kode_bps,
                    'tahun' => $tahun,
                ],
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                is_string($latestProgramTimestamp) ? $latestProgramTimestamp : null,
                '/metodologi#anti-double-count',
            ),
        ];
    }

    private function findWilayahByKode(string $kodeBps): ?object
    {
        if (! self::isValidKodeBps($kodeBps)) {
            return null;
        }

        return DB::selectOne(
            <<<'SQL'
                SELECT
                    id,
                    kode_bps,
                    nama,
                    tipe,
                    populasi,
                    kemiskinan_pct,
                    ST_Y(COALESCE(centroid, ST_Centroid(geom))) AS centroid_lat,
                    ST_X(COALESCE(centroid, ST_Centroid(geom))) AS centroid_lng
                FROM wilayah
                WHERE kode_bps = ?
                LIMIT 1
            SQL,
            [$kodeBps]
        );
    }

    /**
     * @return list<array{kode_bps: string, nama: string, tipe: string}>
     */
    private function fetchBreadcrumbs(string $kodeBps): array
    {
        $rows = DB::select(
            <<<'SQL'
                WITH RECURSIVE ancestors AS (
                    SELECT id, kode_bps, nama, tipe, parent_id, 0 AS depth
                    FROM wilayah
                    WHERE kode_bps = ?
                    UNION ALL
                    SELECT w.id, w.kode_bps, w.nama, w.tipe, w.parent_id, a.depth + 1
                    FROM wilayah w
                    INNER JOIN ancestors a ON w.id = a.parent_id
                    WHERE a.depth < 10
                )
                SELECT kode_bps, nama, tipe
                FROM ancestors
                ORDER BY depth DESC
            SQL,
            [$kodeBps]
        );

        return array_map(static fn (object $row): array => [
            'kode_bps' => (string) $row->kode_bps,
            'nama' => (string) $row->nama,
            'tipe' => (string) $row->tipe,
        ], $rows);
    }

    /**
     * @return list<object>
     */
    private function fetchGeoJsonRows(string $matchColumn, int $id, float $tolerance): array
    {
        $whereClause = match ($matchColumn) {
            'parent_id' => 'w.parent_id = ?',
            'id' => 'w.id = ?',
            default => throw new \InvalidArgumentException("Unsupported match column: {$matchColumn}"),
        };

        return DB::select(
            <<<SQL
                SELECT
                    w.kode_bps,
                    w.nama,
                    w.tipe,
                    (w.geom IS NOT NULL) AS has_polygon,
                    CASE
                        WHEN w.geom IS NOT NULL THEN ST_AsGeoJSON(ST_SimplifyPreserveTopology(w.geom, ?))
                        WHEN w.centroid IS NOT NULL THEN ST_AsGeoJSON(w.centroid)
                        ELSE NULL
                    END AS geojson_geometry
                FROM wilayah w
                WHERE {$whereClause}
                ORDER BY w.kode_bps ASC
            SQL,
            [$tolerance, $id]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatChildSummary(object $row): array
    {
        $hasData = (bool) ($row->has_data ?? false);

        return [
            'kode_bps' => (string) $row->kode_bps,
            'nama' => (string) $row->nama,
            'tipe' => (string) $row->tipe,
            'populasi' => $row->populasi !== null ? (int) $row->populasi : null,
            'kemiskinan_pct' => $row->kemiskinan_pct !== null
                ? bcadd((string) $row->kemiskinan_pct, '0', 2)
                : null,
            'centroid' => $this->formatCentroid($row),
            'has_data' => $hasData,
            'total_paket' => (int) ($row->total_paket ?? 0),
            'total_pagu' => bcadd((string) ($row->total_pagu ?? '0'), '0', 2),
            'total_kontrak' => bcadd((string) ($row->total_kontrak ?? '0'), '0', 2),
            'temuan_prioritas' => (int) ($row->temuan_prioritas ?? 0),
            'lewat_tenggat_count' => (int) ($row->lewat_tenggat_count ?? 0),
            'pct_dokumen_lengkap' => $hasData && $row->pct_dokumen_lengkap !== null
                ? (float) $row->pct_dokumen_lengkap
                : null,
        ];
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function formatCentroid(object $row): ?array
    {
        if ($row->centroid_lat === null || $row->centroid_lng === null) {
            return null;
        }

        return [
            'lat' => (float) $row->centroid_lat,
            'lng' => (float) $row->centroid_lng,
        ];
    }

    /**
     * Compute 6 ascending quantile breakpoints across regions where has_data is true.
     *
     * @param  list<array<string, mixed>>  $children
     * @return list<float>
     */
    private function computeChoroplethBreaks(array $children, string $metric): array
    {
        $values = [];

        foreach ($children as $child) {
            if (! ($child['has_data'] ?? false)) {
                continue;
            }

            $raw = $child[$metric] ?? null;
            if ($raw === null) {
                continue;
            }

            $values[] = (float) $raw;
        }

        $count = count($values);
        if ($count === 0) {
            return [];
        }

        sort($values, SORT_NUMERIC);

        $breaks = [];
        for ($step = 1; $step <= 6; $step++) {
            $position = ($step / 6) * ($count - 1);
            $lowerIndex = (int) floor($position);
            $upperIndex = (int) ceil($position);
            $weight = $position - $lowerIndex;

            $interpolated = $lowerIndex === $upperIndex
                ? $values[$lowerIndex]
                : $values[$lowerIndex] + (($values[$upperIndex] - $values[$lowerIndex]) * $weight);

            $breaks[] = round($interpolated, 2);
        }

        return $breaks;
    }

    /**
     * @param  list<int>  $wilayahIds
     */
    private function latestPaketTimestamp(array $wilayahIds, int $tahun): ?string
    {
        if ($wilayahIds === []) {
            return null;
        }

        $max = DB::table('paket')
            ->whereIn('wilayah_id', $wilayahIds)
            ->where('tahun', $tahun)
            ->max('terakhir_dilihat');

        return is_string($max) && $max !== '' ? $max : null;
    }
}
