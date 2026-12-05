<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Wilayah\Services\CoverageQueryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CoverageRegistrySeeder extends Seeder
{
    /**
     * Registry rows are materialised only for levels that can actually carry
     * budget documents. Kecamatan/desa coverage is synthesised at query time
     * as "belum_diproses" instead of storing ~1.2M rows here.
     *
     * @var list<string>
     */
    public const REGISTRY_LEVELS = ['nasional', 'provinsi', 'kabupaten'];

    public function run(): void
    {
        $now = now();
        $tahun = 2026;

        DB::table('wilayah')
            ->select('id')
            ->whereIn('tipe', self::REGISTRY_LEVELS)
            ->orderBy('id')
            ->chunk(1000, function ($wilayahRows) use ($now, $tahun): void {
                $buffer = [];

                foreach ($wilayahRows as $wilayahRow) {
                    foreach (CoverageQueryService::DATA_TYPES as $jenisData) {
                        $buffer[] = [
                            'wilayah_id' => (int) $wilayahRow->id,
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

                        if (count($buffer) >= 500) {
                            $this->upsertRows($buffer);
                            $buffer = [];
                        }
                    }
                }

                if ($buffer !== []) {
                    $this->upsertRows($buffer);
                }
            });
    }

    /**
     * Insert default rows without overwriting existing ingested coverage metrics.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function upsertRows(array $rows): void
    {
        DB::table('coverage_registry')->insertOrIgnore($rows);
    }
}
