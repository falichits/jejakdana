<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\CoverageRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NationalWilayahDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_directory_exposes_all_38_provinces(): void
    {
        $this->seed();

        $response = $this->getJson('/api/v1/wilayah?parent=00');

        $response->assertOk()
            ->assertJsonCount(38, 'data')
            ->assertJsonPath('meta.parent.kode_bps', '00')
            ->assertJsonPath('data.0.kode_bps', '11')
            ->assertJsonPath('data.37.kode_bps', '96');
    }

    public function test_nested_directory_contains_national_regencies_districts_and_villages(): void
    {
        $this->seed();

        $this->getJson('/api/v1/wilayah?parent=35')
            ->assertOk()
            ->assertJsonCount(38, 'data');

        $this->getJson('/api/v1/wilayah?parent=3204')
            ->assertOk()
            ->assertJsonPath('meta.parent.kode_bps', '3204')
            ->assertJsonCount(31, 'data');

        $this->getJson('/api/v1/wilayah?parent=3578')
            ->assertOk()
            ->assertJsonCount(31, 'data');
    }

    public function test_region_coverage_endpoint_keeps_uningested_values_explicit(): void
    {
        $this->seed();

        $response = $this->getJson('/api/v1/wilayah/35/cakupan-data?tahun=2026');

        $response->assertOk()
            ->assertJsonPath('meta.parent.kode_bps', '35')
            ->assertJsonPath('meta.registry_available', true);

        $items = collect($response->json('data'))->flatMap(static fn (array $region): array => $region['items']);
        $apbd = $items->firstWhere('jenis_data', 'apbd');

        $this->assertNotNull($apbd);
        $this->assertSame('belum_diproses', $apbd['status']);
        $this->assertSame(0, $apbd['total_available']);
        $this->assertNull($apbd['total_expected']);
        $this->assertNull($apbd['coverage_pct']);
    }

    public function test_unknown_region_is_rejected_for_directory_and_coverage(): void
    {
        $this->seed();

        $this->getJson('/api/v1/wilayah?parent=999999')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/999999/cakupan-data')->assertStatus(404);
    }

    public function test_coverage_registry_seeder_is_idempotent_and_preserves_ingested_metrics(): void
    {
        $this->seed();

        $jatimId = DB::table('wilayah')->where('kode_bps', '35')->value('id');
        $this->assertNotNull($jatimId);

        DB::table('coverage_registry')
            ->where('wilayah_id', $jatimId)
            ->where('tahun', 2026)
            ->where('jenis_data', 'paket')
            ->update([
                'total_available' => 42,
                'total_expected' => 50,
                'coverage_pct' => 84.00,
                'status' => 'sebagian',
                'sumber_url' => 'https://lpse.surabaya.go.id',
                'catatan_batasan' => 'Data terverifikasi',
            ]);

        $this->seed(CoverageRegistrySeeder::class);

        $row = DB::table('coverage_registry')
            ->where('wilayah_id', $jatimId)
            ->where('tahun', 2026)
            ->where('jenis_data', 'paket')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(42, (int) $row->total_available);
        $this->assertSame(50, (int) $row->total_expected);
        $this->assertSame('sebagian', (string) $row->status);
        $this->assertSame('https://lpse.surabaya.go.id', (string) $row->sumber_url);
    }
}
