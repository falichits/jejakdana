<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Shared\Support\CacheVersion;
use Database\Seeders\CoverageRegistrySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportProvinceBoundariesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_valid_province_boundaries_and_centroids_idempotently(): void
    {
        $this->seed(WilayahSeeder::class);
        $this->seed(CoverageRegistrySeeder::class);

        $feature = [
            'type' => 'Feature',
            'properties' => ['code' => '11', 'name' => 'Aceh', 'longitude' => 96.9, 'latitude' => 4.2],
            'geometry' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[[[96.8, 4.1], [97.0, 4.1], [97.0, 4.3], [96.8, 4.3], [96.8, 4.1]]]],
            ],
        ];
        $path = tempnam(sys_get_temp_dir(), 'province-geojson-');
        self::assertNotFalse($path);
        file_put_contents($path, json_encode(['type' => 'FeatureCollection', 'features' => [$feature]], JSON_THROW_ON_ERROR));

        try {
            $this->artisan('jejakdana:import-province-boundaries', ['--file' => $path, '--dry-run' => true])
                ->expectsOutputToContain('[DRY RUN] Validated')
                ->assertExitCode(1); // The production command intentionally requires all 38 features.

            $this->assertSame(0, DB::table('wilayah')->where('kode_bps', '11')->whereNotNull('geom')->count());

            // Supply every seeded province using the same valid polygon, with each official code/centroid.
            $features = DB::table('wilayah')->where('tipe', 'provinsi')->get(['kode_bps', 'nama'])->map(
                static fn (object $region): array => [
                    'type' => 'Feature',
                    'properties' => ['code' => $region->kode_bps, 'name' => $region->nama, 'longitude' => 110.0, 'latitude' => -2.0],
                    'geometry' => $feature['geometry'],
                ],
            )->all();
            file_put_contents($path, json_encode(['type' => 'FeatureCollection', 'features' => $features], JSON_THROW_ON_ERROR));

            $this->artisan('jejakdana:import-province-boundaries', ['--file' => $path])
                ->expectsOutputToContain('[OK] Imported 38 province geometries')
                ->assertSuccessful();
            $this->artisan('jejakdana:import-province-boundaries', ['--file' => $path])->assertSuccessful();

            $this->assertSame(38, DB::table('wilayah')->where('tipe', 'provinsi')->whereNotNull('geom')->count());
            $this->assertSame(38, DB::table('wilayah')->where('tipe', 'provinsi')->whereNotNull('centroid')->count());
            $this->assertGreaterThan(1, CacheVersion::current('wilayah'));
            $this->assertSame(0, DB::table('paket')->count());
        } finally {
            @unlink($path);
        }
    }
}
