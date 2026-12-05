<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rebuild mv_wilayah_ringkasan so parent regions roll up descendant packages
     * bottom-up without fan-out while preserving the unique (wilayah_id, tahun) key.
     */
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_mv_wilayah_ringkasan');
        DB::statement('DROP MATERIALIZED VIEW IF EXISTS mv_wilayah_ringkasan');

        DB::statement(<<<'SQL'
            CREATE MATERIALIZED VIEW mv_wilayah_ringkasan AS
            WITH RECURSIVE paket_ancestors AS (
                SELECT DISTINCT
                    pk.wilayah_id AS ancestor_id,
                    pk.wilayah_id AS leaf_wilayah_id,
                    0 AS depth
                FROM paket pk
                WHERE pk.wilayah_id IS NOT NULL
                UNION ALL
                SELECT
                    w.parent_id AS ancestor_id,
                    pa.leaf_wilayah_id,
                    pa.depth + 1
                FROM wilayah w
                INNER JOIN paket_ancestors pa ON w.id = pa.ancestor_id
                WHERE w.parent_id IS NOT NULL
                  AND pa.depth < 10
            ),
            ancestor_map AS (
                SELECT DISTINCT ancestor_id, leaf_wilayah_id
                FROM paket_ancestors
            ),
            temuan_agg AS (
                SELECT
                    paket_id,
                    COUNT(*) FILTER (WHERE tingkat = 'prioritas' AND is_active) AS temuan_prioritas,
                    COUNT(*) FILTER (WHERE jenis = 'tenggat_terlampaui' AND is_active) AS lewat_tenggat_count
                FROM temuan
                GROUP BY paket_id
            ),
            rolled_up AS (
                SELECT
                    am.ancestor_id AS wilayah_id,
                    pk.tahun,
                    TRUE AS has_data,
                    COUNT(pk.id) AS total_paket,
                    COALESCE(SUM(pk.pagu), 0) AS total_pagu,
                    COALESCE(SUM(pk.nilai_kontrak), 0) AS total_kontrak,
                    COALESCE(SUM(t.temuan_prioritas), 0)::bigint AS temuan_prioritas,
                    COALESCE(SUM(t.lewat_tenggat_count), 0)::bigint AS lewat_tenggat_count,
                    ROUND(
                        100.0 * COUNT(pk.id) FILTER (
                            WHERE EXISTS (
                                SELECT 1 FROM dokumen d
                                WHERE d.paket_id = pk.id
                                  AND d.tipe IN ('kontrak', 'rab')
                                  AND d.status_akses = 'terbuka'
                            )
                        ) / NULLIF(COUNT(pk.id), 0),
                        2
                    ) AS pct_dokumen_lengkap
                FROM ancestor_map am
                INNER JOIN paket pk ON pk.wilayah_id = am.leaf_wilayah_id
                LEFT JOIN temuan_agg t ON t.paket_id = pk.id
                GROUP BY am.ancestor_id, pk.tahun
            )
            SELECT
                w.id AS wilayah_id,
                w.kode_bps,
                w.tipe,
                COALESCE(r.tahun, 0) AS tahun,
                COALESCE(r.has_data, FALSE) AS has_data,
                COALESCE(r.total_paket, 0) AS total_paket,
                COALESCE(r.total_pagu, 0) AS total_pagu,
                COALESCE(r.total_kontrak, 0) AS total_kontrak,
                COALESCE(r.temuan_prioritas, 0)::bigint AS temuan_prioritas,
                COALESCE(r.lewat_tenggat_count, 0)::bigint AS lewat_tenggat_count,
                r.pct_dokumen_lengkap
            FROM wilayah w
            LEFT JOIN rolled_up r ON r.wilayah_id = w.id
        SQL);

        DB::statement('CREATE UNIQUE INDEX idx_mv_wilayah_ringkasan ON mv_wilayah_ringkasan (wilayah_id, tahun)');
    }

    /**
     * Restore the original direct-join materialized view definition.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_mv_wilayah_ringkasan');
        DB::statement('DROP MATERIALIZED VIEW IF EXISTS mv_wilayah_ringkasan');

        DB::statement(<<<'SQL'
            CREATE MATERIALIZED VIEW mv_wilayah_ringkasan AS
            SELECT
                w.id AS wilayah_id,
                w.kode_bps,
                w.tipe,
                COALESCE(pk.tahun, 0) AS tahun,
                (COUNT(pk.id) > 0) AS has_data,
                COUNT(pk.id) AS total_paket,
                COALESCE(SUM(pk.pagu), 0) AS total_pagu,
                COALESCE(SUM(pk.nilai_kontrak), 0) AS total_kontrak,
                COALESCE(SUM(t.temuan_prioritas), 0)::bigint AS temuan_prioritas,
                COALESCE(SUM(t.lewat_tenggat_count), 0)::bigint AS lewat_tenggat_count,
                ROUND(
                    100.0 * COUNT(pk.id) FILTER (
                        WHERE EXISTS (
                            SELECT 1 FROM dokumen d
                            WHERE d.paket_id = pk.id
                              AND d.tipe IN ('kontrak', 'rab')
                              AND d.status_akses = 'terbuka'
                        )
                    ) / NULLIF(COUNT(pk.id), 0),
                    2
                ) AS pct_dokumen_lengkap
            FROM wilayah w
            LEFT JOIN paket pk ON pk.wilayah_id = w.id
            LEFT JOIN (
                SELECT
                    paket_id,
                    COUNT(*) FILTER (WHERE tingkat = 'prioritas' AND is_active) AS temuan_prioritas,
                    COUNT(*) FILTER (WHERE jenis = 'tenggat_terlampaui' AND is_active) AS lewat_tenggat_count
                FROM temuan
                GROUP BY paket_id
            ) t ON t.paket_id = pk.id
            GROUP BY w.id, w.kode_bps, w.tipe, COALESCE(pk.tahun, 0)
        SQL);

        DB::statement('CREATE UNIQUE INDEX idx_mv_wilayah_ringkasan ON mv_wilayah_ringkasan (wilayah_id, tahun)');
    }
};
