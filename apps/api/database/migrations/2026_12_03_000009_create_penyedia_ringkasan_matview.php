<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE MATERIALIZED VIEW mv_penyedia_ringkasan AS
            WITH won_packages AS (
                SELECT ps.penyedia_id, ps.paket_id
                FROM peserta ps
                WHERE ps.menang = TRUE
                UNION
                SELECT k.penyedia_id, k.paket_id
                FROM kontrak k
            ),
            temuan_flags AS (
                SELECT
                    paket_id,
                    BOOL_OR(jenis = 'tenggat_terlampaui' AND is_active = TRUE) AS has_lewat_tenggat
                FROM temuan
                GROUP BY paket_id
            )
            SELECT
                p.id AS penyedia_id,
                COUNT(pk.id) FILTER (
                    WHERE pk.tahun >= (EXTRACT(YEAR FROM CURRENT_DATE)::int - 2)
                )::bigint AS total_paket_3_tahun,
                COUNT(pk.id)::bigint AS total_paket_semua,
                COUNT(DISTINCT pk.instansi_id) FILTER (
                    WHERE pk.tahun >= (EXTRACT(YEAR FROM CURRENT_DATE)::int - 2)
                )::bigint AS jumlah_opd,
                COUNT(pk.id) FILTER (
                    WHERE COALESCE(tf.has_lewat_tenggat, FALSE) = TRUE
                )::bigint AS lewat_tenggat_count,
                ROUND(
                    AVG(100.0 * pk.nilai_kontrak / NULLIF(pk.pagu, 0)) FILTER (
                        WHERE pk.pagu > 0 AND pk.nilai_kontrak IS NOT NULL
                    ),
                    2
                ) AS avg_rasio_kontrak_pagu,
                SUM(pk.nilai_kontrak) AS total_nilai_kontrak
            FROM penyedia p
            LEFT JOIN won_packages wp ON wp.penyedia_id = p.id
            LEFT JOIN paket pk ON pk.id = wp.paket_id
            LEFT JOIN temuan_flags tf ON tf.paket_id = pk.id
            GROUP BY p.id
        SQL);

        DB::statement('CREATE UNIQUE INDEX idx_mv_penyedia_ringkasan ON mv_penyedia_ringkasan (penyedia_id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_mv_penyedia_ringkasan');
        DB::statement('DROP MATERIALIZED VIEW IF EXISTS mv_penyedia_ringkasan');
    }
};
