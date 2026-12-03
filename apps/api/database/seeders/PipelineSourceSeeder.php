<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Shared\Enums\StatusSumberPipeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PipelineSourceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $now = now();
        $wilayahIds = DB::table('wilayah')
            ->whereIn('kode_bps', ['3578', '3515', '3573'])
            ->pluck('id', 'kode_bps');

        $sources = [
            [
                'kode' => 'lpse_surabaya',
                'nama' => 'LPSE Kota Surabaya',
                'base_url' => 'https://lpse.surabaya.go.id',
                'wilayah_id' => $wilayahIds['3578'] ?? null,
                'robots_allowed' => true,
                'status' => StatusSumberPipeline::Aktif->value,
                'consecutive_failures' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'kode' => 'lpse_sidoarjo',
                'nama' => 'LPSE Kabupaten Sidoarjo',
                'base_url' => 'https://lpse.sidoarjokab.go.id',
                'wilayah_id' => $wilayahIds['3515'] ?? null,
                'robots_allowed' => true,
                'status' => StatusSumberPipeline::Aktif->value,
                'consecutive_failures' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'kode' => 'lpse_malang',
                'nama' => 'LPSE Kota Malang',
                'base_url' => 'https://lpse.malangkota.go.id',
                'wilayah_id' => $wilayahIds['3573'] ?? null,
                'robots_allowed' => true,
                'status' => StatusSumberPipeline::Aktif->value,
                'consecutive_failures' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('pipeline_sources')->upsert(
            $sources,
            ['kode'],
            ['nama', 'base_url', 'wilayah_id', 'updated_at']
        );
    }
}
