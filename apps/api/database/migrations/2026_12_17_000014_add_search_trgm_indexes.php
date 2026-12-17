<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS idx_wilayah_nama_trgm ON wilayah USING gin (nama gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_paket_nama_trgm ON paket USING gin (nama gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_paket_kode_trgm ON paket USING gin (kode_paket gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_penyedia_nama_trgm ON penyedia USING gin (nama gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_paket_tahun_pagu_id ON paket (tahun, pagu DESC NULLS LAST, id ASC)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_temuan_active_tingkat ON temuan (paket_id, tingkat) WHERE is_active = true');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_temuan_active_tingkat');
        DB::statement('DROP INDEX IF EXISTS idx_paket_tahun_pagu_id');
        DB::statement('DROP INDEX IF EXISTS idx_penyedia_nama_trgm');
        DB::statement('DROP INDEX IF EXISTS idx_paket_kode_trgm');
        DB::statement('DROP INDEX IF EXISTS idx_paket_nama_trgm');
        DB::statement('DROP INDEX IF EXISTS idx_wilayah_nama_trgm');
    }
};
