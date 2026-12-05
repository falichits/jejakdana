<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Penyedia\Services\PenyediaQueryService;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use BackedEnum;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CacheAndSharedTypesTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_wilayah_summary_bumps_cache_version_without_touching_unrelated_keys(): void
    {
        $this->seed(TestFixtureSeeder::class);

        Cache::put('jejakdana:unrelated:sentinel', 'keep-me-intact', 600);
        Cache::put('horizon:sentinel', 'horizon-active', 600);
        Cache::put('api-read:limiter-sentinel', 42, 600);

        $versionBefore = CacheVersion::current('wilayah');

        $initialResponse = $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026');
        $initialResponse->assertOk()
            ->assertJsonPath('meta.has_data_count', 0);

        $initialRungkut = collect($initialResponse->json('data'))
            ->firstWhere('kode_bps', '357803');
        $this->assertIsArray($initialRungkut);
        $this->assertSame(0, $initialRungkut['total_paket']);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Bina Marga Kota Surabaya',
            'nama_normalized' => 'dinas bina marga kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-CACHE-WIL-01',
            'tahun' => 2026,
            'nama' => 'Peningkatan Drainase Rungkut Baru',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 750000000.00,
            'hps' => 720000000.00,
            'nilai_kontrak' => 700000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9601',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('a', 64),
        ]);

        app(BelanjaAggregationService::class)->refreshWilayahSummary();

        $this->assertSame($versionBefore + 1, CacheVersion::current('wilayah'));

        $refreshedResponse = $this->getJson('/api/v1/wilayah?parent=3578&tahun=2026');
        $refreshedResponse->assertOk()
            ->assertJsonPath('meta.has_data_count', 1);

        $refreshedRungkut = collect($refreshedResponse->json('data'))
            ->firstWhere('kode_bps', '357803');
        $this->assertIsArray($refreshedRungkut);
        $this->assertSame(1, $refreshedRungkut['total_paket']);
        $this->assertSame('750000000.00', $refreshedRungkut['total_pagu']);

        $this->assertSame('keep-me-intact', Cache::get('jejakdana:unrelated:sentinel'));
        $this->assertSame('horizon-active', Cache::get('horizon:sentinel'));
        $this->assertSame(42, Cache::get('api-read:limiter-sentinel'));
    }

    public function test_refresh_penyedia_summary_bumps_penyedia_cache_version(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Perumahan Rakyat Kota Surabaya',
            'nama_normalized' => 'dinas perumahan rakyat kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $penyedia = Penyedia::create([
            'nama' => 'PT Konstruksi Nusantara Jaya',
            'nama_normalized' => 'pt konstruksi nusantara jaya',
            'npwp_hmac' => hash_hmac('sha256', '098765432109876', 'test-pepper'),
            'bentuk_usaha' => 'PT',
            'alamat' => 'Jl. Basuki Rahmat No. 12, Surabaya',
            'wilayah_id' => $surabaya->id,
        ]);

        $paket1 = Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-CACHE-PEN-01',
            'tahun' => 2026,
            'nama' => 'Pembangunan Halte Trans Semanggi',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => 950000000.00,
            'nilai_kontrak' => 900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $surabaya->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9701',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('b', 64),
        ]);

        Kontrak::create([
            'paket_id' => $paket1->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '010/KTR-PRK/2026',
            'nilai' => 900000000.00,
            'tanggal_ttd' => '2026-03-10',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        $penyediaService = app(PenyediaQueryService::class);
        $penyediaService->refreshPenyediaSummary();

        $versionAfterInitialRefresh = CacheVersion::current('penyedia');
        $this->assertGreaterThanOrEqual(2, $versionAfterInitialRefresh);

        Cache::put('jejakdana:unrelated:sentinel', 'keep-penyedia-sentinel', 600);

        $endpoint = '/api/v1/penyedia/'.$penyedia->public_id;
        $firstResponse = $this->getJson($endpoint);
        $firstResponse->assertOk()
            ->assertJsonPath('data.ringkasan.total_paket_semua', 1)
            ->assertJsonPath('data.ringkasan.total_nilai_kontrak', '900000000.00')
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', 90.0);
        $this->assertStringContainsString('"avg_rasio_kontrak_pagu":90.0', (string) $firstResponse->getContent());

        $expectedCacheKey = CacheVersion::key(
            'penyedia',
            sprintf('show:%s:1:10', strtolower((string) $penyedia->public_id))
        );
        $this->assertTrue(Cache::has($expectedCacheKey));

        // 404 responses must never be cached
        $missingUuid = '00000000-0000-4000-8000-000000000000';
        $this->getJson('/api/v1/penyedia/'.$missingUuid)->assertStatus(404);
        $this->assertFalse(Cache::has(CacheVersion::key('penyedia', "show:{$missingUuid}:1:10")));

        // Add a second won package; before matview/cache refresh, response remains cached at 1 package and 90.0
        $paket2 = Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-CACHE-PEN-02',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Taman Kota Surabaya',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => 1000000000.00,
            'nilai_kontrak' => 1000000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $surabaya->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/9702',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('c', 64),
        ]);

        Kontrak::create([
            'paket_id' => $paket2->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '011/KTR-PRK/2026',
            'nilai' => 1000000000.00,
            'tanggal_ttd' => '2026-04-20',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        $cachedHitResponse = $this->getJson($endpoint);
        $cachedHitResponse->assertOk()
            ->assertJsonPath('data.ringkasan.total_paket_semua', 1)
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', 90.0);
        $this->assertStringContainsString('"avg_rasio_kontrak_pagu":90.0', (string) $cachedHitResponse->getContent());

        // Refreshing penyedia summary bumps version and serves fresh stats immediately
        $penyediaService->refreshPenyediaSummary();
        $this->assertSame($versionAfterInitialRefresh + 1, CacheVersion::current('penyedia'));

        $refreshedResponse = $this->getJson($endpoint);
        $refreshedResponse->assertOk()
            ->assertJsonPath('data.ringkasan.total_paket_semua', 2)
            ->assertJsonPath('data.ringkasan.total_nilai_kontrak', '1900000000.00')
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', 95.0);
        $this->assertStringContainsString('"avg_rasio_kontrak_pagu":95.0', (string) $refreshedResponse->getContent());

        $this->assertSame('keep-penyedia-sentinel', Cache::get('jejakdana:unrelated:sentinel'));
    }

    public function test_production_code_never_flushes_cache_and_declares_all_thirteen_backed_enums(): void
    {
        foreach (File::allFiles(app_path()) as $file) {
            $contents = File::get($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/Cache::flush\s*\(|::flushdb\s*\(|::flushall\s*\(/i',
                $contents,
                "Prohibited cache/redis flush call found in {$file->getRelativePathname()}"
            );
        }

        $expectedEnums = [
            'ProvenanceLabel',
            'LevelPembelanjaan',
            'JenisKegiatan',
            'JenisPaket',
            'MetodePengadaan',
            'StatusPaket',
            'PresisiLokasi',
            'StatusAksesDokumen',
            'JenisTemuan',
            'TingkatTemuan',
            'StatusSumberPipeline',
            'StatusModerasi',
            'StatusPpid',
        ];

        $enumFiles = collect(File::files(app_path('Domain/Shared/Enums')))
            ->map(static fn ($file): string => $file->getFilenameWithoutExtension())
            ->sort()
            ->values()
            ->all();

        $sortedExpected = $expectedEnums;
        sort($sortedExpected);
        $this->assertSame($sortedExpected, $enumFiles);

        foreach ($expectedEnums as $enumName) {
            /** @var class-string<BackedEnum> $fqcn */
            $fqcn = "App\\Domain\\Shared\\Enums\\{$enumName}";
            $this->assertTrue(enum_exists($fqcn), "Enum {$fqcn} does not exist.");

            $values = array_map(static fn (BackedEnum $case): int|string => $case->value, $fqcn::cases());
            $this->assertNotEmpty($values);
            $this->assertSame($values, array_values(array_unique($values)));
        }
    }
}
