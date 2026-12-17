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
     * List active administrative region pins hierarchically by context region so maps stay fast
     * even when a province has 290+ Kecamatan and 6,500+ Desa/Gampong:
     * - context '00'       -> Nasional + 38 Provinsi
     * - context '11' (2d)  -> + all Kab/Kota in province 11
     * - context '1108'(4d) -> + all Kecamatan in Kab/Kota 1108
     * - context '110801'+  -> + all Desa/Gampong in Kecamatan 110801
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>, provenance: array<string, mixed>}
     */
    public function listPins(int $tahun, string $contextKode = '00'): array
    {
        $scopeClauses = ["w.tipe IN ('nasional', 'provinsi')"];
        $scopeBindings = [];

        $len = strlen($contextKode);
        if ($contextKode !== '00' && $len >= 2) {
            $provPrefix = substr($contextKode, 0, 2);
            $scopeClauses[] = "(w.tipe = 'kabupaten' AND w.kode_bps LIKE ?)";
            $scopeBindings[] = $provPrefix.'%';
        }
        if ($contextKode !== '00' && $len >= 4) {
            $kabPrefix = substr($contextKode, 0, 4);
            $scopeClauses[] = "(w.tipe = 'kecamatan' AND w.kode_bps LIKE ?)";
            $scopeBindings[] = $kabPrefix.'%';
        }
        if ($contextKode !== '00' && $len >= 6) {
            $kecPrefix = substr($contextKode, 0, 6);
            $scopeClauses[] = "(w.tipe IN ('desa', 'kelurahan') AND w.kode_bps LIKE ?)";
            $scopeBindings[] = $kecPrefix.'%';
        }

        $scopeSql = implode(' OR ', $scopeClauses);

        $rows = DB::select(
            <<<SQL
                SELECT
                    w.kode_bps,
                    w.nama,
                    w.tipe,
                    ST_Y(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lat,
                    ST_X(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lng,
                    COALESCE(mv.total_paket, 0) AS total_paket,
                    COALESCE(NULLIF(mv.total_pagu, 0), (SELECT COALESCE(SUM(pr.pagu), 0) FROM program pr WHERE pr.wilayah_id = w.id AND pr.tahun = ? AND pr.is_transfer = FALSE)) AS total_pagu,
                    COALESCE(mv.total_kontrak, 0) AS total_kontrak,
                    COALESCE(mv.temuan_prioritas, 0) AS temuan_prioritas,
                    (SELECT COUNT(*) FROM paket pk WHERE pk.wilayah_id = w.id AND pk.tahun = ?) AS direct_paket
                FROM wilayah w
                LEFT JOIN mv_wilayah_ringkasan mv
                    ON mv.wilayah_id = w.id
                    AND mv.tahun = ?
                WHERE COALESCE(w.centroid, w.geom) IS NOT NULL
                    AND ({$scopeSql})
                    AND (
                        mv.has_data = TRUE
                        OR EXISTS (
                            SELECT 1 FROM program pr
                            WHERE pr.wilayah_id = w.id
                                AND pr.tahun = ?
                                AND pr.is_transfer = FALSE
                        )
                    )
                ORDER BY
                    CASE w.tipe
                        WHEN 'nasional' THEN 1
                        WHEN 'provinsi' THEN 2
                        WHEN 'kabupaten' THEN 3
                        WHEN 'kecamatan' THEN 4
                        ELSE 5
                    END ASC,
                    w.kode_bps ASC
                LIMIT 500
            SQL,
            array_merge([$tahun, $tahun, $tahun], $scopeBindings, [$tahun])
        );

        $pins = array_map(fn (object $row): array => [
            'kode_bps' => (string) $row->kode_bps,
            'nama' => (string) $row->nama,
            'tipe' => (string) $row->tipe,
            'centroid' => $this->formatCentroid($row),
            'total_paket' => (int) $row->total_paket,
            'direct_paket' => (int) $row->direct_paket,
            'total_pagu' => bcadd((string) $row->total_pagu, '0', 2),
            'total_kontrak' => bcadd((string) $row->total_kontrak, '0', 2),
            'temuan_prioritas' => (int) $row->temuan_prioritas,
        ], $rows);

        return [
            'data' => $pins,
            'meta' => [
                'tahun' => $tahun,
                'total' => count($pins),
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                now(),
                '/metodologi#wilayah-choropleth',
            ),
        ];
    }

    /**
     * List map pins strictly for a single administrative zoom level within an optional viewport bbox.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}|null  $bbox
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>, provenance: array<string, mixed>}
     */
    public function listPinsByLevel(int $tahun, string $level, ?array $bbox = null): array
    {
        $tipeSql = match ($level) {
            'nasional' => "w.tipe = 'nasional'",
            'provinsi' => "w.tipe = 'provinsi'",
            'kabupaten' => "w.tipe = 'kabupaten'",
            'kecamatan' => "w.tipe = 'kecamatan'",
            'desa' => "w.tipe IN ('desa', 'kelurahan')",
            default => "w.tipe = 'provinsi'",
        };

        $bindings = [$tahun];
        $bboxSql = '';
        if ($bbox !== null && $level !== 'nasional') {
            $bboxSql = 'AND w.centroid IS NOT NULL AND w.centroid && ST_MakeEnvelope(?, ?, ?, ?, 4326)';
            array_push($bindings, $bbox[0], $bbox[1], $bbox[2], $bbox[3]);
        }

        $limit = match ($level) {
            'nasional' => 1,
            'provinsi' => 40,
            'kabupaten' => 260,
            'kecamatan' => 220,
            'desa' => 120,
            default => 100,
        };

        $orderBySql = 'COALESCE(mv.total_paket, 0) DESC, COALESCE(mv.total_pagu, 0) DESC, w.kode_bps ASC';
        if ($bbox !== null && in_array($level, ['kecamatan', 'desa'], true)) {
            $centerLng = ($bbox[0] + $bbox[2]) / 2.0;
            $centerLat = ($bbox[1] + $bbox[3]) / 2.0;
            $orderBySql = '(CASE WHEN COALESCE(mv.total_paket, 0) > 0 THEN 0 ELSE 1 END) ASC, w.centroid <-> ST_SetSRID(ST_MakePoint(?, ?), 4326) ASC, w.kode_bps ASC';
            array_push($bindings, $centerLng, $centerLat);
        }

        $centroidRequiredSql = $level === 'nasional'
            ? 'COALESCE(w.centroid, w.geom) IS NOT NULL'
            : 'w.centroid IS NOT NULL';

        $paguSelectSql = in_array($level, ['nasional', 'provinsi', 'kabupaten'], true)
            ? 'COALESCE(NULLIF(mv.total_pagu, 0), (SELECT COALESCE(SUM(pr.pagu), 0) FROM program pr WHERE pr.wilayah_id = w.id AND pr.tahun = ? AND pr.is_transfer = FALSE)) AS total_pagu'
            : 'COALESCE(mv.total_pagu, 0) AS total_pagu';

        $directPaketSql = in_array($level, ['nasional', 'provinsi', 'kabupaten'], true)
            ? '(SELECT COUNT(*) FROM paket pk WHERE pk.wilayah_id = w.id AND pk.tahun = ?) AS direct_paket'
            : 'COALESCE(mv.total_paket, 0) AS direct_paket';

        if (in_array($level, ['nasional', 'provinsi', 'kabupaten'], true)) {
            array_unshift($bindings, $tahun, $tahun);
        }

        $rows = DB::select(
            <<<SQL
                SELECT
                    w.kode_bps,
                    w.nama,
                    w.tipe,
                    ST_Y(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lat,
                    ST_X(COALESCE(w.centroid, ST_Centroid(w.geom))) AS centroid_lng,
                    COALESCE(mv.total_paket, 0) AS total_paket,
                    {$paguSelectSql},
                    COALESCE(mv.total_kontrak, 0) AS total_kontrak,
                    COALESCE(mv.temuan_prioritas, 0) AS temuan_prioritas,
                    {$directPaketSql}
                FROM wilayah w
                LEFT JOIN mv_wilayah_ringkasan mv
                    ON mv.wilayah_id = w.id
                    AND mv.tahun = ?
                WHERE {$centroidRequiredSql}
                    AND {$tipeSql}
                    {$bboxSql}
                ORDER BY
                    {$orderBySql}
                LIMIT {$limit}
            SQL,
            $bindings,
        );

        $pins = array_map(fn (object $row): array => [
            'kode_bps' => (string) $row->kode_bps,
            'nama' => (string) $row->nama,
            'tipe' => (string) $row->tipe,
            'centroid' => $this->formatCentroid($row),
            'total_paket' => (int) $row->total_paket,
            'direct_paket' => (int) $row->direct_paket,
            'total_pagu' => bcadd((string) $row->total_pagu, '0', 2),
            'total_kontrak' => bcadd((string) $row->total_kontrak, '0', 2),
            'temuan_prioritas' => (int) $row->temuan_prioritas,
        ], $rows);

        return [
            'data' => $pins,
            'meta' => [
                'tahun' => $tahun,
                'level' => $level,
                'total' => count($pins),
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                now(),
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
    public function geoJson(string $kodeBps, string $zoom, ?int $tahun = null): ?array
    {
        $region = $this->findWilayahByKode($kodeBps);
        if ($region === null) {
            return null;
        }

        $effectiveTahun = $tahun ?? (int) date('Y');
        $tolerance = self::ZOOM_TOLERANCES[$zoom] ?? self::ZOOM_TOLERANCES['provinsi'];

        $rows = $this->fetchGeoJsonRows('parent_id', (int) $region->id, $tolerance, $effectiveTahun);
        if ($rows === []) {
            $rows = $this->fetchGeoJsonRows('id', (int) $region->id, $tolerance, $effectiveTahun);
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
                    'has_data' => (bool) $row->has_data,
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

        $isNational = (string) $region->kode_bps === '00';
        $kode = (string) $region->kode_bps;

        $regionId = (int) $region->id;
        $applyProgramScope = static function ($query) use ($isNational, $regionId): void {
            if ($isNational) {
                $query->where(static function ($nested) use ($regionId): void {
                    $nested->where('p.wilayah_id', $regionId)
                        ->orWhere(static function ($pusat): void {
                            $pusat->where('p.level_pembelanjaan', 'pusat')
                                ->where('p.is_transfer', false);
                        });
                });
            } else {
                $query->where('p.wilayah_id', $regionId);
            }
        };

        $sumberPemasukan = DB::table('program as p')
            ->join('sumber_dana as sd', 'sd.id', '=', 'p.sumber_dana_id')
            ->selectRaw('sd.kode, sd.nama, sd.tipe, p.is_transfer, COALESCE(SUM(p.pagu), 0) AS total_pagu, SUM(p.realisasi) AS total_realisasi, COUNT(p.id) AS jumlah_program')
            ->tap($applyProgramScope)
            ->where('p.tahun', $tahun)
            ->groupBy('sd.kode', 'sd.nama', 'sd.tipe', 'p.is_transfer')
            ->orderByDesc('total_pagu')
            ->get()
            ->map(static fn (object $row): array => [
                'kode' => (string) $row->kode,
                'nama' => (string) $row->nama,
                'tipe' => (string) $row->tipe,
                'is_transfer' => (bool) $row->is_transfer,
                'total_pagu' => bcadd((string) $row->total_pagu, '0', 2),
                'total_realisasi' => $row->total_realisasi !== null ? bcadd((string) $row->total_realisasi, '0', 2) : null,
                'jumlah_program' => (int) $row->jumlah_program,
            ])
            ->values()
            ->all();

        $alokasiProgram = DB::table('program as p')
            ->join('instansi as i', 'i.id', '=', 'p.instansi_id')
            ->join('sumber_dana as sd', 'sd.id', '=', 'p.sumber_dana_id')
            ->leftJoin('wilayah as w', 'w.id', '=', 'p.wilayah_id')
            ->tap($applyProgramScope)
            ->where('p.tahun', $tahun)
            ->orderByDesc('p.pagu')
            ->limit(65)
            ->get([
                'p.id',
                'p.kode',
                'p.nama',
                'p.pagu',
                'p.realisasi',
                'p.level_pembelanjaan',
                'p.is_transfer',
                'p.provenance_label',
                'p.sumber_url',
                'p.diambil_pada',
                'i.nama as instansi_nama',
                'sd.kode as sumber_dana_kode',
                'sd.nama as sumber_dana_nama',
                'w.kode_bps as wilayah_kode',
                'w.nama as wilayah_nama',
            ])
            ->map(static fn (object $row): array => [
                'kode' => (string) $row->kode,
                'nama' => (string) $row->nama,
                'instansi_nama' => (string) $row->instansi_nama,
                'level_pembelanjaan' => (string) $row->level_pembelanjaan,
                'is_transfer' => (bool) $row->is_transfer,
                'pagu' => bcadd((string) $row->pagu, '0', 2),
                'realisasi' => $row->realisasi !== null ? bcadd((string) $row->realisasi, '0', 2) : null,
                'sumber_dana' => [
                    'kode' => (string) $row->sumber_dana_kode,
                    'nama' => (string) $row->sumber_dana_nama,
                ],
                'wilayah_kode' => $row->wilayah_kode !== null ? (string) $row->wilayah_kode : null,
                'wilayah_nama' => $row->wilayah_nama !== null ? (string) $row->wilayah_nama : null,
                'provenance' => ApiResponse::provenance(
                    (string) $row->provenance_label,
                    (string) $row->sumber_url !== '' ? (string) $row->sumber_url : null,
                    $row->diambil_pada !== null ? (string) $row->diambil_pada : null,
                ),
            ])
            ->values()
            ->all();

        $subtreeByLevel = collect(
            $isNational
                ? DB::select(
                    'SELECT level_pembelanjaan, COALESCE(SUM(pagu), 0) AS total_pagu, SUM(realisasi) AS total_realisasi, COUNT(*) AS jumlah_program FROM v_belanja_unik WHERE tahun = ? GROUP BY level_pembelanjaan',
                    [$tahun]
                )
                : DB::select(
                    <<<'SQL'
                        WITH RECURSIVE subtree AS (
                            SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                            UNION ALL
                            SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                        )
                        SELECT level_pembelanjaan, COALESCE(SUM(pagu), 0) AS total_pagu, SUM(realisasi) AS total_realisasi, COUNT(*) AS jumlah_program
                        FROM v_belanja_unik
                        WHERE tahun = ? AND wilayah_id IN (SELECT id FROM subtree)
                        GROUP BY level_pembelanjaan
                    SQL,
                    [$kode, $tahun]
                )
        )->keyBy('level_pembelanjaan');

        $subtreeTransferTotal = $isNational
            ? DB::selectOne(
                'SELECT COALESCE(SUM(pagu), 0) AS total_pagu, COUNT(*) AS jumlah_program FROM program WHERE tahun = ? AND is_transfer = TRUE',
                [$tahun]
            )
            : DB::selectOne(
                <<<'SQL'
                    WITH RECURSIVE subtree AS (
                        SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                        UNION ALL
                        SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                    )
                    SELECT COALESCE(SUM(pagu), 0) AS total_pagu, COUNT(*) AS jumlah_program
                    FROM program
                    WHERE tahun = ? AND is_transfer = TRUE AND wilayah_id IN (SELECT id FROM subtree)
                SQL,
                [$kode, $tahun]
            );

        $penerimaSummary = $isNational
            ? DB::selectOne(
                'SELECT COALESCE(SUM(pm.nilai), 0) AS total_nilai, COUNT(*) AS jumlah_baris FROM penerima_manfaat pm INNER JOIN kegiatan k ON k.id = pm.kegiatan_id INNER JOIN program p ON p.id = k.program_id WHERE p.tahun = ?',
                [$tahun]
            )
            : DB::selectOne(
                <<<'SQL'
                    WITH RECURSIVE subtree AS (
                        SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                        UNION ALL
                        SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                    )
                    SELECT COALESCE(SUM(pm.nilai), 0) AS total_nilai, COUNT(*) AS jumlah_baris
                    FROM penerima_manfaat pm
                    INNER JOIN kegiatan k ON k.id = pm.kegiatan_id
                    INNER JOIN program p ON p.id = k.program_id
                    WHERE p.tahun = ? AND pm.wilayah_id IN (SELECT id FROM subtree)
                SQL,
                [$kode, $tahun]
            );

        $layerDefs = [
            ['lapis' => 1, 'kode' => 'pusat', 'nama' => 'APBN — Pusat', 'keterangan' => 'K/L, satker, KPPN setempat', 'mode' => 'belanja'],
            ['lapis' => 2, 'kode' => 'transfer', 'nama' => 'Transfer ke Daerah', 'keterangan' => 'DAU, DAK fisik/nonfisik, Dana Desa (dipisah anti double-count)', 'mode' => 'transfer'],
            ['lapis' => 3, 'kode' => 'provinsi', 'nama' => 'APBD Provinsi', 'keterangan' => 'Dinas provinsi, Sekda, UPTD', 'mode' => 'belanja'],
            ['lapis' => 4, 'kode' => 'kabkota', 'nama' => 'APBD Kabupaten/Kota', 'keterangan' => 'Dinas kab/kota, OPD daerah', 'mode' => 'belanja'],
            ['lapis' => 5, 'kode' => 'kecamatan', 'nama' => 'Kecamatan / Kelurahan', 'keterangan' => 'Anggaran kecamatan, Alokasi Dana Kelurahan', 'mode' => 'belanja'],
            ['lapis' => 6, 'kode' => 'desa', 'nama' => 'Desa (APBDes)', 'keterangan' => 'Dana Desa + ADD + bagi hasil', 'mode' => 'belanja'],
            ['lapis' => 7, 'kode' => 'rt_rw', 'nama' => 'RT / RW & Penerima Manfaat', 'keterangan' => 'Bantuan operasional / hibah (Moda Penerima Manfaat)', 'mode' => 'penerima'],
        ];

        $tujuhLapis = array_map(static function (array $def) use ($subtreeByLevel, $subtreeTransferTotal, $penerimaSummary): array {
            if ($def['mode'] === 'transfer') {
                $count = (int) ($subtreeTransferTotal->jumlah_program ?? 0);

                return [
                    'lapis' => $def['lapis'],
                    'kode' => $def['kode'],
                    'nama' => $def['nama'],
                    'keterangan' => $def['keterangan'],
                    'is_transfer' => true,
                    'has_data' => $count > 0,
                    'total_pagu' => $count > 0 ? bcadd((string) $subtreeTransferTotal->total_pagu, '0', 2) : null,
                    'total_realisasi' => null,
                    'jumlah_entri' => $count,
                ];
            }

            if ($def['mode'] === 'penerima') {
                $count = (int) ($penerimaSummary->jumlah_baris ?? 0);

                return [
                    'lapis' => $def['lapis'],
                    'kode' => $def['kode'],
                    'nama' => $def['nama'],
                    'keterangan' => $def['keterangan'],
                    'is_transfer' => false,
                    'has_data' => $count > 0,
                    'total_pagu' => $count > 0 ? bcadd((string) $penerimaSummary->total_nilai, '0', 2) : null,
                    'total_realisasi' => null,
                    'jumlah_entri' => $count,
                ];
            }

            $row = $subtreeByLevel->get($def['kode']);
            $count = (int) ($row->jumlah_program ?? 0);

            return [
                'lapis' => $def['lapis'],
                'kode' => $def['kode'],
                'nama' => $def['nama'],
                'keterangan' => $def['keterangan'],
                'is_transfer' => false,
                'has_data' => $count > 0,
                'total_pagu' => $count > 0 ? bcadd((string) $row->total_pagu, '0', 2) : null,
                'total_realisasi' => $count > 0 && $row->total_realisasi !== null ? bcadd((string) $row->total_realisasi, '0', 2) : null,
                'jumlah_entri' => $count,
            ];
        }, $layerDefs);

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
                'tujuh_lapis' => $tujuhLapis,
                'sumber_pemasukan' => $sumberPemasukan,
                'alokasi_program' => $alokasiProgram,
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
    private function fetchGeoJsonRows(string $matchColumn, int $id, float $tolerance, int $tahun): array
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
                    (
                        EXISTS (
                            SELECT 1 FROM mv_wilayah_ringkasan mv
                            WHERE mv.wilayah_id = w.id
                                AND mv.tahun = ?
                                AND mv.has_data = TRUE
                        )
                        OR EXISTS (
                            SELECT 1 FROM coverage_registry cr
                            WHERE cr.wilayah_id = w.id
                                AND cr.tahun = ?
                                AND cr.jenis_data = 'paket'
                                AND cr.total_available > 0
                        )
                    ) AS has_data,
                    CASE
                        WHEN w.geom IS NOT NULL THEN ST_AsGeoJSON(ST_SimplifyPreserveTopology(w.geom, ?))
                        WHEN w.centroid IS NOT NULL THEN ST_AsGeoJSON(w.centroid)
                        ELSE NULL
                    END AS geojson_geometry
                FROM wilayah w
                WHERE {$whereClause}
                ORDER BY w.kode_bps ASC
            SQL,
            [$tahun, $tahun, $tolerance, $id]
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
