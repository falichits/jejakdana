<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use App\Http\Requests\Api\V1\SearchRequest;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Meilisearch\Client;
use Tests\TestCase;
use Throwable;

class SearchApiTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_INDEX_PREFIX = 'jejakdana_test_';

    private string $originalMeilisearchHost = '';

    private string $originalMeilisearchKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalMeilisearchHost = (string) config('jejakdana.meilisearch_host', 'http://meilisearch:7700');
        $this->originalMeilisearchKey = (string) config('jejakdana.meilisearch_key', '');
    }

    protected function tearDown(): void
    {
        $this->cleanupTestIndexes();

        parent::tearDown();
    }

    public function test_search_sync_and_grouped_search_returns_typo_tolerant_results_capped_at_eight(): void
    {
        $this->seed(TestFixtureSeeder::class);

        Config::set('jejakdana.meilisearch_prefix', self::TEST_INDEX_PREFIX);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $wonocolo = Wilayah::query()->where('kode_bps', '357802')->firstOrFail();

        $instansi = Instansi::create([
            'nama' => 'Dinas Sumber Daya Air Kota Surabaya',
            'nama_normalized' => 'dinas sumber daya air kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $this->createPaket([
                'kode_paket' => sprintf('PKT-RNG-%02d', $i),
                'nama' => sprintf('Normalisasi Saluran Drainase Rungkut Paket %d', $i),
                'pagu' => (1000000000 + ($i * 100000000)),
                'satker' => 'Dinas Sumber Daya Air',
                'ppk_inisial' => 'B.S.',
                'lokasi_text' => 'Kecamatan Rungkut, Surabaya',
                'instansi_id' => $instansi->id,
                'wilayah_id' => $rungkut->id,
            ]);
        }

        // Unrelated package should not pollute Rungkut typo search
        $this->createPaket([
            'kode_paket' => 'PKT-WNC-01',
            'nama' => 'Peningkatan Jalan Wonocolo',
            'pagu' => 900000000.00,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $wonocolo->id,
        ]);

        for ($i = 1; $i <= 3; $i++) {
            Penyedia::create([
                'nama' => sprintf('CV Rungkut Konstruksi %d', $i),
                'nama_normalized' => sprintf('cv rungkut konstruksi %d', $i),
                'npwp_hmac' => hash_hmac('sha256', sprintf('01234567890123%d', $i), 'test-pepper'),
                'bentuk_usaha' => 'CV',
                'alamat' => 'Jl. Rungkut Industri No. '.$i,
                'wilayah_id' => $rungkut->id,
            ]);
        }

        Penyedia::create([
            'nama' => 'PT Wonocolo Mandiri',
            'nama_normalized' => 'pt wonocolo mandiri',
            'npwp_hmac' => hash_hmac('sha256', '999999999999991', 'test-pepper'),
            'bentuk_usaha' => 'PT',
            'wilayah_id' => $wonocolo->id,
        ]);

        $this->artisan('jejakdana:search-sync')
            ->assertExitCode(0);

        $response = $this->getJson('/api/v1/cari?q=rungkt');

        $response->assertOk()
            ->assertJsonPath('meta.query', 'rungkt')
            ->assertJsonPath('meta.engine', 'meilisearch')
            ->assertJsonPath('provenance.label', 'sistem')
            ->assertJsonPath('provenance.sumber_url', null)
            ->assertJsonPath('provenance.metodologi_url', '/metodologi#pencarian')
            ->assertJsonStructure([
                'data' => [
                    'proyek' => [
                        '*' => ['public_id', 'kode_paket', 'nama', 'tahun', 'wilayah_nama', 'pagu', 'status'],
                    ],
                    'penyedia' => [
                        '*' => ['public_id', 'nama', 'bentuk_usaha', 'wilayah_nama'],
                    ],
                    'wilayah' => [
                        '*' => ['kode_bps', 'nama', 'tipe'],
                    ],
                ],
                'meta' => ['query', 'total', 'engine'],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        $data = $response->json('data');
        $total = (int) $response->json('meta.total');

        $this->assertGreaterThan(0, count($data['proyek']));
        $this->assertGreaterThan(0, count($data['penyedia']));
        $this->assertGreaterThan(0, count($data['wilayah']));
        $this->assertSame('357803', $data['wilayah'][0]['kode_bps']);
        $this->assertSame('Rungkut', $data['wilayah'][0]['nama']);

        $bucketTotal = count($data['proyek']) + count($data['penyedia']) + count($data['wilayah']);
        $this->assertSame($bucketTotal, $total);
        $this->assertLessThanOrEqual(8, $total);

        // Verify strict ISO-8601 provenance timestamp
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
            (string) $response->json('provenance.diambil_pada')
        );

        // Zero NPWP, npwp_hmac, PPK, or sequential ID exposure in API response
        $rawBody = strtolower((string) $response->getContent());
        $this->assertStringNotContainsString('npwp_hmac', $rawBody);
        $this->assertStringNotContainsString('npwp', $rawBody);
        $this->assertStringNotContainsString('ppk', $rawBody);
        foreach ($data['proyek'] as $item) {
            $this->assertArrayNotHasKey('id', $item);
            $this->assertArrayNotHasKey('ppk_inisial', $item);
        }
        foreach ($data['penyedia'] as $item) {
            $this->assertArrayNotHasKey('id', $item);
            $this->assertArrayNotHasKey('npwp_hmac', $item);
            $this->assertArrayNotHasKey('npwp', $item);
        }
        foreach ($data['wilayah'] as $item) {
            $this->assertArrayNotHasKey('id', $item);
        }

        // Verify Meilisearch stored documents directly exclude npwp_hmac, npwp, and ppk fields (UU PDP)
        $client = new Client(
            $this->originalMeilisearchHost,
            $this->originalMeilisearchKey !== '' ? $this->originalMeilisearchKey : null
        );
        $paketDocs = $client->index(self::TEST_INDEX_PREFIX.'paket')->getDocuments()->getResults();
        $penyediaDocs = $client->index(self::TEST_INDEX_PREFIX.'penyedia')->getDocuments()->getResults();

        $this->assertNotEmpty($paketDocs);
        $this->assertNotEmpty($penyediaDocs);

        foreach ($paketDocs as $doc) {
            $this->assertArrayNotHasKey('ppk_inisial', $doc);
            $this->assertArrayNotHasKey('ppk', $doc);
            $this->assertArrayNotHasKey('npwp_hmac', $doc);
            $this->assertArrayNotHasKey('npwp', $doc);
        }
        foreach ($penyediaDocs as $doc) {
            $this->assertArrayNotHasKey('npwp_hmac', $doc);
            $this->assertArrayNotHasKey('npwp', $doc);
            $this->assertArrayNotHasKey('alamat', $doc);
        }

        // Verify unused bucket slots redistribute up to 8 when only one bucket matches
        for ($i = 1; $i <= 6; $i++) {
            $this->createPaket([
                'kode_paket' => sprintf('PKT-SOLO-%02d', $i),
                'nama' => sprintf('Pengadaan Solar Panel Paket %d', $i),
                'instansi_id' => $instansi->id,
                'wilayah_id' => $wonocolo->id,
            ]);
        }

        $this->artisan('jejakdana:search-sync')->assertExitCode(0);

        $soloResponse = $this->getJson('/api/v1/cari?q=solar')->assertOk();
        $this->assertCount(6, $soloResponse->json('data.proyek'));
        $this->assertCount(0, $soloResponse->json('data.penyedia'));
        $this->assertCount(0, $soloResponse->json('data.wilayah'));
        $this->assertSame(6, $soloResponse->json('meta.total'));

        // Empty query result still returns 200 with all three grouped buckets as empty arrays
        $emptyResponse = $this->getJson('/api/v1/cari?q=zzzznotfound')->assertOk();
        $this->assertSame(['proyek' => [], 'penyedia' => [], 'wilayah' => []], $emptyResponse->json('data'));
        $this->assertSame(0, $emptyResponse->json('meta.total'));
        $this->assertSame('meilisearch', $emptyResponse->json('meta.engine'));
    }

    public function test_search_falls_back_gracefully_to_postgres_when_meilisearch_is_unreachable(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();

        $instansi = Instansi::create([
            'nama' => 'Dinas Perumahan Rakyat Kota Surabaya',
            'nama_normalized' => 'dinas perumahan rakyat kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $this->createPaket([
                'kode_paket' => sprintf('PKT-FB-%02d', $i),
                'nama' => sprintf('Rehabilitasi Jalan Lingkungan Rungkut %d', $i),
                'pagu' => 500000000.00 + ($i * 50000000),
                'instansi_id' => $instansi->id,
                'wilayah_id' => $rungkut->id,
            ]);
        }

        for ($i = 1; $i <= 3; $i++) {
            Penyedia::create([
                'nama' => sprintf('PT Rungkut Karya %d', $i),
                'nama_normalized' => sprintf('pt rungkut karya %d', $i),
                'npwp_hmac' => hash_hmac('sha256', sprintf('55443322110099%d', $i), 'test-pepper'),
                'bentuk_usaha' => 'PT',
                'wilayah_id' => $rungkut->id,
            ]);
        }

        Config::set('jejakdana.meilisearch_host', 'http://127.0.0.1:19999');

        $response = $this->getJson('/api/v1/cari?q=rungkut');

        $response->assertOk()
            ->assertJsonPath('meta.query', 'rungkut')
            ->assertJsonPath('meta.engine', 'postgres_fallback')
            ->assertJsonPath('provenance.label', 'sistem')
            ->assertJsonPath('provenance.metodologi_url', '/metodologi#pencarian');

        $data = $response->json('data');
        $total = (int) $response->json('meta.total');

        $this->assertNotEmpty($data['proyek']);
        $this->assertNotEmpty($data['penyedia']);
        $this->assertNotEmpty($data['wilayah']);
        $this->assertSame('357803', $data['wilayah'][0]['kode_bps']);
        $this->assertSame('Rungkut', $data['wilayah'][0]['nama']);

        $bucketTotal = count($data['proyek']) + count($data['penyedia']) + count($data['wilayah']);
        $this->assertSame($bucketTotal, $total);
        $this->assertLessThanOrEqual(8, $total);

        // Typo tolerance works via pg_trgm in fallback as well (single-word & multi-word)
        $typoFallback = $this->getJson('/api/v1/cari?q=rungkt')
            ->assertOk()
            ->assertJsonPath('meta.engine', 'postgres_fallback');
        $this->assertNotEmpty($typoFallback->json('data.wilayah'));
        $this->assertSame('Rungkut', $typoFallback->json('data.wilayah.0.nama'));

        $multiWordTypo = $this->getJson('/api/v1/cari?q=surabya')
            ->assertOk()
            ->assertJsonPath('meta.engine', 'postgres_fallback');
        $this->assertSame('3578', $multiWordTypo->json('data.wilayah.0.kode_bps'));

        // Wildcard characters in ILIKE fallback are escaped safely and do not match arbitrary rows
        $wildcardResponse = $this->getJson('/api/v1/cari?q='.urlencode('%%__'))
            ->assertOk()
            ->assertJsonPath('meta.engine', 'postgres_fallback');
        $this->assertSame(0, $wildcardResponse->json('meta.total'));

        // Missing Meilisearch index (404 index_not_found) also falls back cleanly to PostgreSQL
        Config::set('jejakdana.meilisearch_host', $this->originalMeilisearchHost);
        Config::set('jejakdana.meilisearch_prefix', 'jejakdana_missing_idx_');
        $this->getJson('/api/v1/cari?q=rungkut')
            ->assertOk()
            ->assertJsonPath('meta.engine', 'postgres_fallback');

        // Never expose raw exception messages or npwp_hmac
        $rawBody = strtolower((string) $response->getContent());
        $this->assertStringNotContainsString('19999', $rawBody);
        $this->assertStringNotContainsString('connection refused', $rawBody);
        $this->assertStringNotContainsString('npwp_hmac', $rawBody);
        $this->assertStringNotContainsString('npwp', $rawBody);

        // Search sync fails cleanly when Meilisearch is unreachable
        Config::set('jejakdana.meilisearch_host', 'http://127.0.0.1:19999');
        $this->artisan('jejakdana:search-sync')
            ->assertExitCode(1);
    }

    public function test_search_rejects_short_or_empty_query_with_422(): void
    {
        $this->getJson('/api/v1/cari?q=a')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q=')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q=%20%20')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q=%20a%20')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Reject NUL/control characters so PostgreSQL fallback never hits SQLSTATE[22021]
        $this->getJson('/api/v1/cari?q=rung%00kut')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q=rung%0Akut')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->getJson('/api/v1/cari?q=rung%1Bkut')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->assertTrue(
            Validator::make(['q' => "rungkut\n"], (new SearchRequest)->rules())->fails()
        );
    }

    public function test_search_route_attaches_api_read_rate_limiter_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn ($route) => $route->uri());
        $searchRoute = $routes->get('api/v1/cari');

        $this->assertNotNull($searchRoute);
        $this->assertContains('throttle:api-read', $searchRoute->gatherMiddleware());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPaket(array $overrides = []): Paket
    {
        $kode = (string) ($overrides['kode_paket'] ?? uniqid('PKT-', true));

        return Paket::create(array_merge([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => $kode,
            'tahun' => 2026,
            'nama' => "Paket Uji {$kode}",
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => 950000000.00,
            'nilai_kontrak' => 900000000.00,
            'status' => StatusPaket::Aktif,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'jadwal_mulai' => '2026-01-10',
            'jadwal_selesai' => '2026-12-31',
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => "https://lpse.surabaya.go.id/eproc4/lelang/{$kode}/pengumumanlelang",
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', $kode),
        ], $overrides));
    }

    private function cleanupTestIndexes(): void
    {
        try {
            $client = new Client(
                $this->originalMeilisearchHost !== '' ? $this->originalMeilisearchHost : 'http://meilisearch:7700',
                $this->originalMeilisearchKey !== '' ? $this->originalMeilisearchKey : null
            );

            $taskUids = [];
            foreach (['paket', 'penyedia', 'wilayah'] as $suffix) {
                try {
                    $task = $client->deleteIndex(self::TEST_INDEX_PREFIX.$suffix);
                    if (isset($task['taskUid'])) {
                        $taskUids[] = $task['taskUid'];
                    }
                } catch (Throwable) {
                    // Ignore missing index during cleanup
                }
            }

            if ($taskUids !== []) {
                $client->waitForTasks($taskUids, 10000, 50);
            }
        } catch (Throwable) {
            // Ignore cleanup errors if Meilisearch is unreachable
        }
    }
}
