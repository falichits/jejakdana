<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use App\Domain\Wilayah\Services\WilayahQueryService;
use App\Http\Requests\Api\V1\WilayahIndexRequest;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class WilayahApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_wilayah_index_returns_children_with_has_data_and_six_class_breaks(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $wonocolo = Wilayah::query()->where('kode_bps', '357802')->firstOrFail();

        $instansi = Instansi::create([
            'nama' => 'Dinas Pekerjaan Umum Kota Surabaya',
            'nama_normalized' => 'dinas pekerjaan umum kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        $paketRungkut = Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-WIL-01',
            'tahun' => 2026,
            'nama' => 'Peningkatan Jalan Kecamatan Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1500000000.00,
            'hps' => 1450000000.00,
            'nilai_kontrak' => 1400000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9001',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('1', 64),
        ]);

        Dokumen::create([
            'paket_id' => $paketRungkut->id,
            'tipe' => 'kontrak',
            'judul' => 'Kontrak Jalan Rungkut',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        Temuan::create([
            'paket_id' => $paketRungkut->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Jadwal penyelesaian paket melampaui tenggat',
            'detail' => ['hari_terlampaui' => 5],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-WIL-02',
            'tahun' => 2026,
            'nama' => 'Renovasi Posyandu Kecamatan Wonocolo',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::PengadaanLangsung,
            'pagu' => 300000000.00,
            'hps' => 290000000.00,
            'nilai_kontrak' => 280000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $wonocolo->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9002',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('2', 64),
        ]);

        app(BelanjaAggregationService::class)->refreshWilayahSummary();

        $response = $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026');

        $response->assertOk()
            ->assertJsonCount(31, 'data')
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'kode_bps',
                        'nama',
                        'tipe',
                        'populasi',
                        'kemiskinan_pct',
                        'centroid',
                        'has_data',
                        'total_paket',
                        'total_pagu',
                        'total_kontrak',
                        'temuan_prioritas',
                        'lewat_tenggat_count',
                        'pct_dokumen_lengkap',
                    ],
                ],
                'meta' => [
                    'parent' => ['kode_bps', 'nama', 'tipe'],
                    'tahun',
                    'metric',
                    'total',
                    'has_data_count',
                    'choropleth_breaks',
                    'filters_applied',
                ],
                'provenance' => [
                    'label',
                    'sumber_url',
                    'diambil_pada',
                    'metodologi_url',
                ],
            ]);

        $children = collect($response->json('data'));
        $withData = $children->where('has_data', true)->values();
        $withoutData = $children->where('has_data', false)->values();

        $this->assertCount(2, $withData);
        $this->assertCount(29, $withoutData);

        foreach ($withoutData as $emptyRegion) {
            $this->assertSame(0, $emptyRegion['total_paket']);
            $this->assertSame('0.00', $emptyRegion['total_pagu']);
            $this->assertNull($emptyRegion['pct_dokumen_lengkap']);
        }

        $rungkutData = $children->firstWhere('kode_bps', '357803');
        $this->assertNotNull($rungkutData);
        $this->assertTrue($rungkutData['has_data']);
        $this->assertSame(1, $rungkutData['total_paket']);
        $this->assertSame('1500000000.00', $rungkutData['total_pagu']);
        $this->assertSame(1, $rungkutData['temuan_prioritas']);
        $this->assertSame(1, $rungkutData['lewat_tenggat_count']);
        $this->assertEquals(100.0, $rungkutData['pct_dokumen_lengkap']);

        $wonocoloData = $children->firstWhere('kode_bps', '357802');
        $this->assertNotNull($wonocoloData);
        $this->assertTrue($wonocoloData['has_data']);
        $this->assertEquals(0.0, $wonocoloData['pct_dokumen_lengkap']);

        $breaks = $response->json('meta.choropleth_breaks');
        $this->assertIsArray($breaks);
        $this->assertCount(6, $breaks);

        for ($i = 0; $i < count($breaks) - 1; $i++) {
            $this->assertLessThanOrEqual($breaks[$i + 1], $breaks[$i]);
        }
        $this->assertEquals(1500000000.0, (float) $breaks[5]);

        // Provenance diambil_pada is normalized to strict ISO-8601 even from PostgreSQL TIMESTAMPTZ
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
            (string) $response->json('provenance.diambil_pada')
        );

        // Alternate choropleth metric computes 6 ascending breaks for pct_dokumen_lengkap (0..100)
        $pctResponse = $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026&metric=pct_dokumen_lengkap')
            ->assertOk();
        $pctBreaks = $pctResponse->json('meta.choropleth_breaks');
        $this->assertCount(6, $pctBreaks);
        $this->assertEquals(100.0, (float) $pctBreaks[5]);

        // Parent rolls up descendant packages from kecamatan to kab/kota and province
        $jatimResponse = $this->getJson('/api/v1/wilayah?parent=35&tahun=2026');
        $jatimResponse->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.has_data_count', 1);

        $surabayaSummary = collect($jatimResponse->json('data'))->firstWhere('kode_bps', '3578');
        $this->assertNotNull($surabayaSummary);
        $this->assertTrue($surabayaSummary['has_data']);
        $this->assertSame(2, $surabayaSummary['total_paket']);
        $this->assertSame('1800000000.00', $surabayaSummary['total_pagu']);

        // GeoJSON has_data stays consistent with rolled-up mv_wilayah_ringkasan per tahun
        $geo2026 = $this->getJson('/api/v1/wilayah/35/geojson?zoom=provinsi&tahun=2026')->assertOk();
        $geoSurabaya2026 = collect($geo2026->json('features'))->firstWhere('properties.kode_bps', '3578');
        $this->assertTrue((bool) ($geoSurabaya2026['properties']['has_data'] ?? false));

        $geo2025 = $this->getJson('/api/v1/wilayah/35/geojson?zoom=provinsi&tahun=2025')->assertOk();
        $geoSurabaya2025 = collect($geo2025->json('features'))->firstWhere('properties.kode_bps', '3578');
        $this->assertFalse((bool) ($geoSurabaya2025['properties']['has_data'] ?? true));

        // Year with no data across children returns empty choropleth_breaks
        $jatimEmptyYear = $this->getJson('/api/v1/wilayah?parent=35&tahun=2025');
        $jatimEmptyYear->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.choropleth_breaks', []);

        // Default parent=00 returns the national province list, ordered by kode_bps
        $this->getJson('/api/v1/wilayah')
            ->assertOk()
            ->assertJsonCount(38, 'data')
            ->assertJsonPath('data.0.kode_bps', '11');

        // Unknown parent and invalid metric fail cleanly
        $this->getJson('/api/v1/wilayah?parent=9999&tahun=2026')->assertStatus(404);
        $this->getJson('/api/v1/wilayah?parent=3578&metric=invalid_metric')
            ->assertStatus(422);
    }

    public function test_wilayah_show_returns_breadcrumbs_and_404_for_unknown_kode(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Kecamatan Rungkut',
            'nama_normalized' => 'kecamatan rungkut',
            'tipe' => 'kecamatan',
            'wilayah_id' => $rungkut->id,
        ]);

        Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-SHOW-01',
            'tahun' => 2026,
            'nama' => 'Pengadaan Meja Pelayanan Kecamatan Rungkut',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::EPurchasing,
            'pagu' => 250000000.00,
            'hps' => 240000000.00,
            'nilai_kontrak' => 235000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9100',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('3', 64),
        ]);

        app(BelanjaAggregationService::class)->refreshWilayahSummary();

        $response = $this->getJson('/api/v1/wilayah/357803?tahun=2026');

        $response->assertOk()
            ->assertJsonPath('data.kode_bps', '357803')
            ->assertJsonPath('data.nama', 'Rungkut')
            ->assertJsonPath('data.ringkasan.has_data', true)
            ->assertJsonPath('data.ringkasan.total_paket', 1)
            ->assertJsonPath('data.ringkasan.total_pagu', '250000000.00')
            ->assertJsonPath('data.ringkasan.total_kontrak', '235000000.00')
            ->assertJsonStructure([
                'data' => [
                    'kode_bps',
                    'nama',
                    'tipe',
                    'populasi',
                    'kemiskinan_pct',
                    'centroid',
                    'breadcrumbs' => [
                        '*' => ['kode_bps', 'nama', 'tipe'],
                    ],
                    'ringkasan' => [
                        'tahun',
                        'has_data',
                        'total_paket',
                        'total_pagu',
                        'total_kontrak',
                        'temuan_prioritas',
                        'lewat_tenggat_count',
                        'pct_dokumen_lengkap',
                    ],
                ],
                'meta',
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        $breadcrumbCodes = array_column($response->json('data.breadcrumbs'), 'kode_bps');
        $this->assertSame(['00', '35', '3578', '357803'], $breadcrumbCodes);

        $this->getJson('/api/v1/wilayah/9999?tahun=2026')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/not-a-code?tahun=2026')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/357803?tahun=invalid')->assertStatus(422);
    }

    public function test_wilayah_geojson_supports_zoom_tolerance_and_etag_304(): void
    {
        $this->seed(TestFixtureSeeder::class);

        // Insert a multi-vertex polygon on Surabaya (3578) with small bends that simplify differently across zoom tolerances
        DB::statement(
            "UPDATE wilayah SET geom = ST_Multi(ST_GeomFromText('POLYGON((112.600 -7.350, 112.650 -7.350, 112.651 -7.349, 112.700 -7.350, 112.800 -7.350, 112.800 -7.200, 112.700 -7.200, 112.600 -7.200, 112.600 -7.350))', 4326)) WHERE kode_bps = '3578'"
        );

        $response = $this->get('/api/v1/wilayah/35/geojson?zoom=provinsi');

        $response->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonCount(3, 'features');

        $etag = $response->headers->get('ETag');
        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertNotNull($etag);
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=86400', $cacheControl);

        $expectedStrongEtag = '"'.hash('sha256', (string) $response->getContent()).'"';
        $this->assertSame($expectedStrongEtag, $etag);

        $features = collect($response->json('features'));
        $surabayaFeature = $features->firstWhere('properties.kode_bps', '3578');
        $sidoarjoFeature = $features->firstWhere('properties.kode_bps', '3515');

        $this->assertNotNull($surabayaFeature);
        $this->assertContains($surabayaFeature['geometry']['type'], ['Polygon', 'MultiPolygon']);

        // Fallback to centroid when geom IS NULL
        $this->assertNotNull($sidoarjoFeature);
        $this->assertSame('Point', $sidoarjoFeature['geometry']['type']);

        // Second request with matching If-None-Match returns 304 Not Modified
        $notModifiedResponse = $this->get('/api/v1/wilayah/35/geojson?zoom=provinsi', [
            'If-None-Match' => $etag,
        ]);
        $notModifiedResponse->assertStatus(304);

        // Coarser nasional zoom produces fewer vertices than kabkota zoom
        $nasionalResponse = $this->getJson('/api/v1/wilayah/35/geojson?zoom=nasional')->assertOk();
        $kabkotaResponse = $this->getJson('/api/v1/wilayah/35/geojson?zoom=kabkota')->assertOk();
        $this->assertNotSame($nasionalResponse->headers->get('ETag'), $kabkotaResponse->headers->get('ETag'));

        // Leaf region with no children falls back to self; null geometry when both geom & centroid are null
        $leafResponse = $this->getJson('/api/v1/wilayah/357803/geojson?zoom=kabkota')
            ->assertOk()
            ->assertJsonPath('type', 'FeatureCollection')
            ->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.kode_bps', '357803')
            ->assertJsonPath('features.0.geometry', null);

        $this->getJson('/api/v1/wilayah/35/geojson?zoom=invalid')->assertStatus(422);
        $this->getJson('/api/v1/wilayah/9999/geojson?zoom=provinsi')->assertStatus(404);
    }

    public function test_wilayah_lapis_dana_separates_spending_from_transfers(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $apbnId = (int) DB::table('sumber_dana')->where('kode', 'APBN')->value('id');
        $ddId = (int) DB::table('sumber_dana')->where('kode', 'DANA_DESA')->value('id');

        $instansiPusat = DB::table('instansi')->insertGetId([
            'nama' => 'Kementerian Keuangan',
            'nama_normalized' => 'kementerian keuangan',
            'tipe' => 'kementerian',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $instansiDesa = DB::table('instansi')->insertGetId([
            'nama' => 'Pemerintah Desa Contoh',
            'nama_normalized' => 'pemerintah desa contoh',
            'tipe' => 'pemdes',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $transferProgramId = DB::table('program')->insertGetId([
            'instansi_id' => $instansiPusat,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'TRF-API-01',
            'nama' => 'Transfer Dana Desa',
            'pagu' => 900000000,
            'sumber_dana_id' => $apbnId,
            'level_pembelanjaan' => 'pusat',
            'is_transfer' => true,
            'provenance_label' => 'portal',
            'sumber_url' => 'https://djpk.kemenkeu.go.id/test-api',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('program')->insert([
            'instansi_id' => $instansiDesa,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'APBDES-API-01',
            'nama' => 'Pembangunan Jalan Desa',
            'pagu' => 900000000,
            'sumber_dana_id' => $ddId,
            'level_pembelanjaan' => 'desa',
            'is_transfer' => false,
            'transfer_id' => $transferProgramId,
            'provenance_label' => 'resmi',
            'sumber_url' => 'https://desa.example.go.id/apbdes-api',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/wilayah/3578/lapis-dana?tahun=2026');

        $response->assertOk()
            ->assertJsonPath('data.wilayah.kode_bps', '3578')
            ->assertJsonPath('data.tahun', 2026)
            ->assertJsonPath(
                'data.catatan_anti_double_count',
                'Transfer ditampilkan terpisah dan tidak dijumlahkan ke total belanja akhir.'
            )
            ->assertJsonPath('provenance.label', 'sistem')
            ->assertJsonPath('provenance.metodologi_url', '/metodologi#anti-double-count');

        $belanjaPerLapis = $response->json('data.belanja_per_lapis');
        $transferTerpisah = $response->json('data.transfer_terpisah');

        $this->assertCount(1, $belanjaPerLapis);
        $this->assertSame('desa', $belanjaPerLapis[0]['level_pembelanjaan']);
        $this->assertEquals(900000000.0, array_sum(array_column($belanjaPerLapis, 'total_pagu')));

        $this->assertCount(1, $transferTerpisah);
        $this->assertSame('pusat', $transferTerpisah[0]['level_pembelanjaan']);
        $this->assertEquals(900000000.0, array_sum(array_column($transferTerpisah, 'total_pagu')));

        $this->getJson('/api/v1/wilayah/9999/lapis-dana?tahun=2026')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/3578/lapis-dana?tahun=1800')->assertStatus(422);
    }

    public function test_wilayah_descendant_ids_cte_returns_surabaya_and_all_31_kecamatans(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $service = app(WilayahQueryService::class);
        $ids = $service->descendantIds('3578');

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $rungkutId = (int) DB::table('wilayah')->where('kode_bps', '357803')->value('id');
        $sidoarjoId = (int) DB::table('wilayah')->where('kode_bps', '3515')->value('id');

        $this->assertCount(32, $ids);
        $this->assertContains($surabayaId, $ids);
        $this->assertContains($rungkutId, $ids);
        $this->assertNotContains($sidoarjoId, $ids);

        $this->assertSame([], $service->descendantIds('9999'));
    }

    public function test_cache_version_bump_invalidates_wilayah_response_cache(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $keyV1 = CacheVersion::key('wilayah', 'index:3578:2026:total_pagu');
        $this->assertSame('wilayah:v1:index:3578:2026:total_pagu', $keyV1);

        // Warm cache on empty state
        $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026')
            ->assertOk()
            ->assertJsonPath('meta.has_data_count', 0);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Kebersihan Kota Surabaya',
            'nama_normalized' => 'dinas kebersihan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);
        Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-CACHE-01',
            'tahun' => 2026,
            'nama' => 'Pengadaan Armada Kebersihan Rungkut',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 500000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9200',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('4', 64),
        ]);
        DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_wilayah_ringkasan');

        // Still cached under v1 before bump
        $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026')
            ->assertOk()
            ->assertJsonPath('meta.has_data_count', 0);

        $newVersion = CacheVersion::bump('wilayah');
        $this->assertSame(2, $newVersion);
        $this->assertSame('wilayah:v2:index:3578:2026:total_pagu', CacheVersion::key('wilayah', 'index:3578:2026:total_pagu'));

        // After version bump, fresh summary is served immediately
        $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026')
            ->assertOk()
            ->assertJsonPath('meta.has_data_count', 1);
    }

    public function test_api_read_rate_limiter_enforces_configured_per_minute_limit(): void
    {
        $this->seed(TestFixtureSeeder::class);

        Config::set('jejakdana.api_read_rate_limit', 2);

        $this->getJson('/api/v1/wilayah')->assertOk();
        $this->getJson('/api/v1/wilayah')->assertOk();
        $this->getJson('/api/v1/wilayah')
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '2')
            ->assertJsonPath('error.code', 'RATE_LIMIT_EXCEEDED');
    }

    public function test_api_read_rate_limiter_falls_back_to_120_when_configured_limit_is_non_positive(): void
    {
        $this->seed(TestFixtureSeeder::class);

        Config::set('jejakdana.api_read_rate_limit', 0);
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
            ->getJson('/api/v1/wilayah')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '120');

        Config::set('jejakdana.api_read_rate_limit', -15);
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.2'])
            ->getJson('/api/v1/wilayah')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '120');
    }

    public function test_kode_bps_validation_rejects_trailing_newline(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $this->assertFalse(WilayahQueryService::isValidKodeBps("3578\n"));
        $this->assertFalse(WilayahQueryService::isValidKodeBps("3578\r\n"));
        $this->assertTrue(WilayahQueryService::isValidKodeBps('3578'));

        $validator = Validator::make(['parent' => "3578\n"], (new WilayahIndexRequest)->rules());
        $this->assertTrue($validator->fails());

        $this->getJson('/api/v1/wilayah/3578%0A')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/3578%0A/geojson')->assertStatus(404);
        $this->getJson('/api/v1/wilayah/3578%0A/lapis-dana')->assertStatus(404);
    }
}
