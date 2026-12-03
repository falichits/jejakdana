<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Wilayah\Services\CoverageQueryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CoverageRegistrySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $tahun = 2026;
        $wilayahIds = DB::table('wilayah')->pluck('id');
        $rows = [];

        foreach ($wilayahIds as $wilayahId) {
            foreach (CoverageQueryService::DATA_TYPES as $jenisData) {
                $rows[] = [
                    'wilayah_id' => (int) $wilayahId,
                    'tahun' => $tahun,
                    'jenis_data' => $jenisData,
                    'total_available' => 0,
                    'total_expected' => null,
                    'coverage_pct' => null,
                    'status' => 'belum_diproses',
                    'sumber_url' => null,
                    'diambil_pada' => null,
                    'catatan_batasan' => 'Belum ada ingestion terverifikasi untuk wilayah dan jenis data ini.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('coverage_registry')->upsert(
                $chunk,
                ['wilayah_id', 'tahun', 'jenis_data'],
                ['total_available', 'total_expected', 'coverage_pct', 'status', 'sumber_url', 'diambil_pada', 'catatan_batasan', 'updated_at'],
            );
        }
    }
}
