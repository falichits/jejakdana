<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Services;

use App\Domain\Shared\Support\CacheVersion;
use Illuminate\Support\Facades\DB;

class BelanjaAggregationService
{
    /**
     * Canonical hierarchy ordering for the 7 funding layers.
     *
     * @var array<string, int>
     */
    private const LEVEL_ORDER = [
        'pusat' => 1,
        'provinsi' => 2,
        'kabkota' => 3,
        'kecamatan' => 4,
        'desa' => 5,
        'rt_rw' => 6,
    ];

    /**
     * Aggregate unique government spending per administrative layer without double-counting transfers.
     *
     * @return array{
     *     belanja_per_lapis: list<array{level_pembelanjaan: string, total_pagu: float, total_realisasi: float}>,
     *     transfer_terpisah: list<array{level_pembelanjaan: string, total_pagu: float}>
     * }
     */
    public function ringkasanPerLapis(int $wilayahId, int $tahun): array
    {
        $belanjaRows = DB::table('v_belanja_unik')
            ->selectRaw('level_pembelanjaan, COALESCE(SUM(pagu), 0) AS total_pagu, COALESCE(SUM(realisasi), 0) AS total_realisasi')
            ->where('wilayah_id', $wilayahId)
            ->where('tahun', $tahun)
            ->groupBy('level_pembelanjaan')
            ->get()
            ->sortBy(static fn (object $row): int => self::LEVEL_ORDER[$row->level_pembelanjaan] ?? 99)
            ->values();

        $transferRows = DB::table('program')
            ->selectRaw('level_pembelanjaan, COALESCE(SUM(pagu), 0) AS total_pagu')
            ->where('wilayah_id', $wilayahId)
            ->where('tahun', $tahun)
            ->where('is_transfer', true)
            ->groupBy('level_pembelanjaan')
            ->get()
            ->sortBy(static fn (object $row): int => self::LEVEL_ORDER[$row->level_pembelanjaan] ?? 99)
            ->values();

        return [
            'belanja_per_lapis' => $belanjaRows->map(static fn (object $row): array => [
                'level_pembelanjaan' => (string) $row->level_pembelanjaan,
                'total_pagu' => (float) $row->total_pagu,
                'total_realisasi' => (float) $row->total_realisasi,
            ])->all(),
            'transfer_terpisah' => $transferRows->map(static fn (object $row): array => [
                'level_pembelanjaan' => (string) $row->level_pembelanjaan,
                'total_pagu' => (float) $row->total_pagu,
            ])->all(),
        ];
    }

    /**
     * Refresh the choropleth regional summary materialized view concurrently once populated.
     */
    public function refreshWilayahSummary(): void
    {
        $matview = DB::selectOne(
            "SELECT ispopulated FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = 'mv_wilayah_ringkasan'"
        );

        if ($matview !== null && (bool) $matview->ispopulated) {
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_wilayah_ringkasan');
        } else {
            DB::statement('REFRESH MATERIALIZED VIEW mv_wilayah_ringkasan');
        }

        CacheVersion::bump('wilayah');
    }
}
