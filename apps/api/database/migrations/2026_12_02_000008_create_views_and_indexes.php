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
            CREATE OR REPLACE VIEW v_belanja_unik AS
            SELECT p.id, p.wilayah_id, p.instansi_id, p.tahun, p.level_pembelanjaan,
                   p.sumber_dana_id, p.pagu, p.realisasi, p.is_transfer, p.transfer_id
            FROM program p
            WHERE p.is_transfer = FALSE
              AND NOT EXISTS (
                  SELECT 1 FROM program child
                  WHERE child.transfer_id = p.id AND child.tahun = p.tahun
              )
        SQL);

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

        // Spasial & Wilayah
        DB::statement('CREATE INDEX idx_wilayah_geom ON wilayah USING GIST (geom)');
        DB::statement('CREATE INDEX idx_wilayah_parent ON wilayah (parent_id, tipe)');
        DB::statement('CREATE INDEX idx_paket_geom ON paket USING GIST (geom_titik) WHERE geom_titik IS NOT NULL');

        // Filter utama & daftar paket
        DB::statement('CREATE INDEX idx_paket_wilayah_tahun_jenis ON paket (wilayah_id, tahun, jenis, status)');
        DB::statement('CREATE INDEX idx_paket_instansi_tahun ON paket (instansi_id, tahun)');
        DB::statement("CREATE INDEX idx_paket_tenggat_aktif ON paket (jadwal_selesai) WHERE status IN ('aktif', 'draft')");

        // Temuan, Snapshot, RAB & Partisipasi
        DB::statement('CREATE INDEX idx_temuan_active ON temuan (jenis, tingkat, dihitung_pada DESC) WHERE is_active = TRUE');
        DB::statement('CREATE INDEX idx_snapshot_paket_waktu ON snapshot (paket_id, diambil_pada DESC)');
        DB::statement('CREATE INDEX idx_rab_item_paket ON rab_item (paket_id)');
        DB::statement('CREATE INDEX idx_harga_acuan_trgm ON harga_acuan USING GIN (uraian_normalized gin_trgm_ops)');
        DB::statement("CREATE INDEX idx_laporan_paket_tampil ON laporan_warga (paket_id, waktu_server DESC) WHERE status_moderasi = 'tampil'");
        DB::statement("CREATE INDEX idx_pengingat_due ON pengingat (jadwal_kirim) WHERE status = 'pending'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_pengingat_due');
        DB::statement('DROP INDEX IF EXISTS idx_laporan_paket_tampil');
        DB::statement('DROP INDEX IF EXISTS idx_harga_acuan_trgm');
        DB::statement('DROP INDEX IF EXISTS idx_rab_item_paket');
        DB::statement('DROP INDEX IF EXISTS idx_snapshot_paket_waktu');
        DB::statement('DROP INDEX IF EXISTS idx_temuan_active');
        DB::statement('DROP INDEX IF EXISTS idx_paket_tenggat_aktif');
        DB::statement('DROP INDEX IF EXISTS idx_paket_instansi_tahun');
        DB::statement('DROP INDEX IF EXISTS idx_paket_wilayah_tahun_jenis');
        DB::statement('DROP INDEX IF EXISTS idx_paket_geom');
        DB::statement('DROP INDEX IF EXISTS idx_wilayah_parent');
        DB::statement('DROP INDEX IF EXISTS idx_wilayah_geom');

        DB::statement('DROP INDEX IF EXISTS idx_mv_wilayah_ringkasan');
        DB::statement('DROP MATERIALIZED VIEW IF EXISTS mv_wilayah_ringkasan');
        DB::statement('DROP VIEW IF EXISTS v_belanja_unik');
    }
};
