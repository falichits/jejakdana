<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Penyedia\Services\PenyediaQueryService;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Carbon\CarbonImmutable;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PenyediaApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private const BANNED_WORDS = [
        'korupsi',
        'korup',
        'fiktif',
        'curang',
        'mark-up',
        'markup',
        'mangkrak',
    ];

    public function test_penyedia_show_returns_deduplicated_portfolio_without_fanout_or_npwp(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();

        $opd1 = Instansi::create([
            'nama' => 'Dinas Sumber Daya Air Kota Surabaya',
            'nama_normalized' => 'dinas sumber daya air kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $opd2 = Instansi::create([
            'nama' => 'Dinas Perumahan Rakyat Kota Surabaya',
            'nama_normalized' => 'dinas perumahan rakyat kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $penyedia = Penyedia::create([
            'nama' => 'PT Karya Konstruksi Jatim',
            'nama_normalized' => 'pt karya konstruksi jatim',
            'npwp_hmac' => hash_hmac('sha256', '012345678901234', 'test-pepper'),
            'bentuk_usaha' => 'PT',
            'alamat' => 'Jl. Ahmad Yani No. 100, Surabaya',
            'wilayah_id' => $surabaya->id,
            'tanggal_berdiri' => '2018-05-14',
        ]);

        // Package 1 (OPD 1): linked via BOTH peserta (menang=true) AND 2 kontrak rows (original + addendum)
        // AND has 2 active temuan rows (1 tenggat_terlampaui + 1 kontrak_mendekati_pagu).
        // Contract/pagu ratio = 950M / 1000M = 95.00%
        $paket1 = $this->createPaket([
            'kode_paket' => 'PKT-PEN-01',
            'tahun' => 2026,
            'nama' => 'Normalisasi Saluran Drainase Rungkut',
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 950000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $opd1->id,
            'wilayah_id' => $rungkut->id,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/7001/pengumumanlelang',
            'terakhir_dilihat' => CarbonImmutable::parse('2026-06-15T10:00:00+07:00'),
        ]);

        Peserta::create([
            'paket_id' => $paket1->id,
            'penyedia_id' => $penyedia->id,
            'harga_penawaran' => 940000000.00,
            'harga_terkoreksi' => 940000000.00,
            'hasil_kualifikasi' => 'Lulus',
            'menang' => true,
        ]);

        $kontrakAwal = Kontrak::create([
            'paket_id' => $paket1->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '001/KTR-SDA/2026',
            'nilai' => 900000000.00,
            'tanggal_ttd' => '2026-02-01',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        Kontrak::create([
            'paket_id' => $paket1->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '001-ADD/KTR-SDA/2026',
            'nilai' => 950000000.00,
            'tanggal_ttd' => '2026-04-15',
            'addendum_dari' => $kontrakAwal->id,
            'alasan_addendum' => 'Penyesuaian volume pekerjaan',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        Temuan::create([
            'paket_id' => $paket1->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Tenggat terlampaui 12 hari',
            'detail' => ['hari_terlampaui' => 12],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        Temuan::create([
            'paket_id' => $paket1->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu,
            'tingkat' => TingkatTemuan::Info,
            'judul_netral' => 'Nilai kontrak 95% dari pagu',
            'detail' => ['rasio_pct' => 95.0],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        // Package 2 (OPD 2): linked via kontrak only.
        // Contract/pagu ratio = 1800M / 2000M = 90.00%
        $paket2 = $this->createPaket([
            'kode_paket' => 'PKT-PEN-02',
            'tahun' => 2025,
            'nama' => 'Pembangunan Rumah Susun Sederhana',
            'pagu' => 2000000000.00,
            'nilai_kontrak' => 1800000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $opd2->id,
            'wilayah_id' => $surabaya->id,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/7002/pengumumanlelang',
            'terakhir_dilihat' => CarbonImmutable::parse('2025-11-20T09:00:00+07:00'),
        ]);

        Kontrak::create([
            'paket_id' => $paket2->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '012/KTR-DPR/2025',
            'nilai' => 1800000000.00,
            'tanggal_ttd' => '2025-05-10',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        // Inactive tenggat_terlampaui must NOT count toward lewat_tenggat_count or temuan_prioritas_count
        Temuan::create([
            'paket_id' => $paket2->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Riwayat tenggat yang sudah selesai',
            'detail' => ['hari_terlampaui' => 3],
            'versi_algoritma' => 'v1.0',
            'is_active' => false,
            'dihitung_pada' => now(),
        ]);

        // Package 3: losing bid (menang = false, no kontrak) must NEVER be counted as won
        $paketLost = $this->createPaket([
            'kode_paket' => 'PKT-PEN-LOST',
            'tahun' => 2026,
            'nama' => 'Paket Kalah Tender',
            'pagu' => 500000000.00,
            'nilai_kontrak' => 450000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $opd1->id,
            'wilayah_id' => $surabaya->id,
        ]);

        Peserta::create([
            'paket_id' => $paketLost->id,
            'penyedia_id' => $penyedia->id,
            'harga_penawaran' => 480000000.00,
            'harga_terkoreksi' => 480000000.00,
            'hasil_kualifikasi' => 'Lulus',
            'menang' => false,
        ]);

        app(PenyediaQueryService::class)->refreshPenyediaSummary();

        $response = $this->getJson('/api/v1/penyedia/'.$penyedia->public_id);

        $response->assertOk()
            ->assertJsonPath('data.penyedia.public_id', (string) $penyedia->public_id)
            ->assertJsonPath('data.penyedia.nama', 'PT Karya Konstruksi Jatim')
            ->assertJsonPath('data.penyedia.bentuk_usaha', 'PT')
            ->assertJsonPath('data.penyedia.alamat', 'Jl. Ahmad Yani No. 100, Surabaya')
            ->assertJsonPath('data.penyedia.wilayah.kode_bps', '3578')
            ->assertJsonPath('data.penyedia.wilayah.nama', 'Kota Surabaya')
            ->assertJsonPath('data.penyedia.wilayah.tipe', 'kabupaten')
            ->assertJsonPath('data.penyedia.tanggal_berdiri', '2018-05-14')
            ->assertJsonPath('data.ringkasan.total_paket_3_tahun', 2)
            ->assertJsonPath('data.ringkasan.total_paket_semua', 2)
            ->assertJsonPath('data.ringkasan.jumlah_opd', 2)
            ->assertJsonPath('data.ringkasan.lewat_tenggat_count', 1)
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', 92.5)
            ->assertJsonPath('data.ringkasan.total_nilai_kontrak', '2750000000.00')
            ->assertJsonCount(2, 'data.paket_dimenangkan')
            ->assertJsonPath('data.paket_dimenangkan.0.public_id', (string) $paket1->public_id)
            ->assertJsonPath('data.paket_dimenangkan.0.kode_paket', 'PKT-PEN-01')
            ->assertJsonPath('data.paket_dimenangkan.0.tahun', 2026)
            ->assertJsonPath('data.paket_dimenangkan.0.pagu', '1000000000.00')
            ->assertJsonPath('data.paket_dimenangkan.0.nilai_kontrak', '950000000.00')
            ->assertJsonPath('data.paket_dimenangkan.0.status', 'aktif')
            ->assertJsonPath('data.paket_dimenangkan.0.instansi_nama', 'Dinas Sumber Daya Air Kota Surabaya')
            ->assertJsonPath('data.paket_dimenangkan.0.wilayah_nama', 'Rungkut')
            ->assertJsonPath('data.paket_dimenangkan.0.temuan_prioritas_count', 1)
            ->assertJsonPath('data.paket_dimenangkan.0.sumber_url', 'https://lpse.surabaya.go.id/eproc4/lelang/7001/pengumumanlelang')
            ->assertJsonPath('data.paket_dimenangkan.1.public_id', (string) $paket2->public_id)
            ->assertJsonPath('data.paket_dimenangkan.1.temuan_prioritas_count', 0)
            ->assertJsonPath('data.tanggapan_resmi', [])
            ->assertJsonPath('meta.pagination.page', 1)
            ->assertJsonPath('meta.pagination.per_page', 10)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.pagination.last_page', 1)
            ->assertJsonStructure([
                'data' => [
                    'penyedia' => [
                        'public_id',
                        'nama',
                        'bentuk_usaha',
                        'alamat',
                        'wilayah' => ['kode_bps', 'nama', 'tipe'],
                        'tanggal_berdiri',
                    ],
                    'ringkasan' => [
                        'total_paket_3_tahun',
                        'total_paket_semua',
                        'jumlah_opd',
                        'lewat_tenggat_count',
                        'avg_rasio_kontrak_pagu',
                        'total_nilai_kontrak',
                    ],
                    'paket_dimenangkan' => [
                        '*' => [
                            'public_id',
                            'kode_paket',
                            'tahun',
                            'nama',
                            'pagu',
                            'nilai_kontrak',
                            'status',
                            'instansi_nama',
                            'wilayah_nama',
                            'temuan_prioritas_count',
                            'sumber_url',
                        ],
                    ],
                    'tanggapan_resmi',
                ],
                'meta' => [
                    'pagination' => ['page', 'per_page', 'total', 'last_page'],
                ],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        // Ensure provenance timestamp is strict ISO-8601
        $this->assertSame('sistem', $response->json('provenance.label'));
        $this->assertSame('/metodologi#penyedia', $response->json('provenance.metodologi_url'));
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
            (string) $response->json('provenance.diambil_pada')
        );

        // Ensure zero internal IDs and zero NPWP / npwp_hmac exposure
        $penyediaPayload = $response->json('data.penyedia');
        $this->assertIsArray($penyediaPayload);
        $this->assertArrayNotHasKey('id', $penyediaPayload);
        $this->assertArrayNotHasKey('npwp_hmac', $penyediaPayload);
        $this->assertArrayNotHasKey('npwp', $penyediaPayload);
        $this->assertArrayNotHasKey('id', $response->json('data.paket_dimenangkan.0'));

        $rawBody = (string) $response->getContent();
        $this->assertStringNotContainsString('npwp_hmac', strtolower($rawBody));
        $this->assertStringNotContainsString('"npwp"', strtolower($rawBody));
        $this->assertStringNotContainsString('npwp', strtolower($rawBody));

        // Neutrality guard: zero banned accusatory words
        $lowerBody = mb_strtolower($rawBody);
        foreach (self::BANNED_WORDS as $banned) {
            $this->assertStringNotContainsString($banned, $lowerBody);
        }
    }

    public function test_penyedia_show_rejects_non_uuid_and_unknown_uuid_with_404(): void
    {
        $this->getJson('/api/v1/penyedia/42')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PENYEDIA_NOT_FOUND');

        $this->getJson('/api/v1/penyedia/not-a-uuid')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PENYEDIA_NOT_FOUND');

        $this->getJson('/api/v1/penyedia/00000000-0000-4000-8000-000000000000')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PENYEDIA_NOT_FOUND');

        $this->getJson('/api/v1/penyedia/00000000-0000-4000-8000-000000000000%0A')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PENYEDIA_NOT_FOUND');
    }

    public function test_penyedia_matview_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_03_000009_create_penyedia_ringkasan_matview.php');

        $existsBefore = DB::selectOne(
            "SELECT matviewname FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = 'mv_penyedia_ringkasan'"
        );
        $this->assertNotNull($existsBefore);

        $indexBefore = DB::selectOne(
            "SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'mv_penyedia_ringkasan' AND indexname = 'idx_mv_penyedia_ringkasan'"
        );
        $this->assertNotNull($indexBefore);

        $migration->down();

        $existsAfterDown = DB::selectOne(
            "SELECT matviewname FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = 'mv_penyedia_ringkasan'"
        );
        $this->assertNull($existsAfterDown);

        $migration->up();

        $existsAfterUp = DB::selectOne(
            "SELECT matviewname FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = 'mv_penyedia_ringkasan'"
        );
        $this->assertNotNull($existsAfterUp);

        $indexAfterUp = DB::selectOne(
            "SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'mv_penyedia_ringkasan' AND indexname = 'idx_mv_penyedia_ringkasan'"
        );
        $this->assertNotNull($indexAfterUp);

        app(PenyediaQueryService::class)->refreshPenyediaSummary();
    }

    public function test_penyedia_handles_3_year_window_null_ratios_pagination_and_verified_tanggapan_resmi(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();

        $opd1 = Instansi::create([
            'nama' => 'Dinas Pendidikan Kota Surabaya',
            'nama_normalized' => 'dinas pendidikan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $opdOld = Instansi::create([
            'nama' => 'Dinas Kesehatan Kota Surabaya',
            'nama_normalized' => 'dinas kesehatan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        // 1. Penyedia with 0 won packages (and 1 uncontracted/null package on another penyedia) returns null ratios, never 0
        $emptyPenyedia = Penyedia::create([
            'nama' => 'CV Tanpa Kontrak',
            'nama_normalized' => 'cv tanpa kontrak',
            'npwp_hmac' => hash_hmac('sha256', '999988887777666', 'test-pepper'),
            'bentuk_usaha' => 'CV',
        ]);

        // 2. Penyedia with 1 package inside 3-year window (2026) and 1 old package (2021) + verified vs unverified tanggapan_resmi
        $penyedia = Penyedia::create([
            'nama' => 'CV Mitra Sejahtera',
            'nama_normalized' => 'cv mitra sejahtera',
            'npwp_hmac' => hash_hmac('sha256', '111122223333444', 'test-pepper'),
            'bentuk_usaha' => 'CV',
            'wilayah_id' => $surabaya->id,
        ]);

        $paketRecent = $this->createPaket([
            'kode_paket' => 'PKT-WIN-2026',
            'tahun' => 2026,
            'nama' => 'Pengadaan Alat Laboratorium 2026',
            'pagu' => 500000000.00,
            'nilai_kontrak' => 450000000.00, // 90.00%
            'status' => StatusPaket::Aktif,
            'instansi_id' => $opd1->id,
            'wilayah_id' => $surabaya->id,
        ]);

        $paketOld = $this->createPaket([
            'kode_paket' => 'PKT-WIN-2021',
            'tahun' => 2021,
            'nama' => 'Pengadaan Meubelair 2021',
            'pagu' => 300000000.00,
            'nilai_kontrak' => null,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $opdOld->id,
            'wilayah_id' => $surabaya->id,
        ]);

        Peserta::create([
            'paket_id' => $paketRecent->id,
            'penyedia_id' => $penyedia->id,
            'menang' => true,
        ]);

        Peserta::create([
            'paket_id' => $paketOld->id,
            'penyedia_id' => $penyedia->id,
            'menang' => true,
        ]);

        $dokumenTanggapan = Dokumen::create([
            'paket_id' => $paketRecent->id,
            'tipe' => 'berita_acara',
            'judul' => 'Surat Klarifikasi Resmi Dinas Pendidikan',
            'url_asli' => 'https://surabaya.go.id/klarifikasi/01.pdf',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        // Verified ('domain') response for this penyedia -> MUST appear
        DB::table('tanggapan_resmi')->insert([
            'objek_tipe' => 'penyedia',
            'objek_id' => $penyedia->id,
            'instansi_id' => $opd1->id,
            'isi' => 'Pekerjaan telah diselesaikan sesuai jadwal kontrak.',
            'email_pengirim_hash' => hash('sha256', 'ppid@surabaya.go.id'),
            'verifikasi' => 'domain',
            'verify_token_hash' => hash('sha256', 'secret-token-1'),
            'dokumen_id' => $dokumenTanggapan->id,
            'tanggal_tanggapan' => CarbonImmutable::parse('2026-07-01T10:00:00+07:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unverified ('belum') response -> MUST NOT appear
        DB::table('tanggapan_resmi')->insert([
            'objek_tipe' => 'penyedia',
            'objek_id' => $penyedia->id,
            'instansi_id' => $opd1->id,
            'isi' => 'Tanggapan belum terverifikasi',
            'email_pengirim_hash' => hash('sha256', 'anon@example.com'),
            'verifikasi' => 'belum',
            'verify_token_hash' => hash('sha256', 'secret-token-2'),
            'tanggal_tanggapan' => CarbonImmutable::parse('2026-07-02T10:00:00+07:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Verified response for different objek_tipe ('paket') -> MUST NOT appear
        DB::table('tanggapan_resmi')->insert([
            'objek_tipe' => 'paket',
            'objek_id' => $paketRecent->id,
            'instansi_id' => $opd1->id,
            'isi' => 'Tanggapan pada objek paket',
            'email_pengirim_hash' => hash('sha256', 'opd@surabaya.go.id'),
            'verifikasi' => 'surat',
            'tanggal_tanggapan' => CarbonImmutable::parse('2026-07-03T10:00:00+07:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(PenyediaQueryService::class)->refreshPenyediaSummary();

        // Empty penyedia: null ratios (never 0)
        $emptyResponse = $this->getJson('/api/v1/penyedia/'.$emptyPenyedia->public_id);
        $emptyResponse->assertOk()
            ->assertJsonPath('data.penyedia.wilayah', null)
            ->assertJsonPath('data.penyedia.tanggal_berdiri', null)
            ->assertJsonPath('data.ringkasan.total_paket_3_tahun', 0)
            ->assertJsonPath('data.ringkasan.total_paket_semua', 0)
            ->assertJsonPath('data.ringkasan.jumlah_opd', 0)
            ->assertJsonPath('data.ringkasan.lewat_tenggat_count', 0)
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', null)
            ->assertJsonPath('data.ringkasan.total_nilai_kontrak', null)
            ->assertJsonPath('data.paket_dimenangkan', [])
            ->assertJsonPath('data.tanggapan_resmi', []);

        // 3-year window vs all-time + verified tanggapan_resmi + pagination
        $pagedResponse = $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?per_page=1&page=2');
        $pagedResponse->assertOk()
            ->assertJsonPath('data.ringkasan.total_paket_3_tahun', 1)
            ->assertJsonPath('data.ringkasan.total_paket_semua', 2)
            ->assertJsonPath('data.ringkasan.jumlah_opd', 1)
            ->assertJsonPath('data.ringkasan.avg_rasio_kontrak_pagu', 90.0)
            ->assertJsonPath('data.ringkasan.total_nilai_kontrak', '450000000.00')
            ->assertJsonCount(1, 'data.paket_dimenangkan')
            ->assertJsonPath('data.paket_dimenangkan.0.public_id', (string) $paketOld->public_id)
            ->assertJsonPath('meta.pagination.page', 2)
            ->assertJsonPath('meta.pagination.per_page', 1)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonCount(1, 'data.tanggapan_resmi')
            ->assertJsonPath('data.tanggapan_resmi.0.instansi_nama', 'Dinas Pendidikan Kota Surabaya')
            ->assertJsonPath('data.tanggapan_resmi.0.verifikasi', 'domain')
            ->assertJsonPath('data.tanggapan_resmi.0.dokumen.judul', 'Surat Klarifikasi Resmi Dinas Pendidikan');

        $rawPaged = (string) $pagedResponse->getContent();
        $this->assertStringNotContainsString('email_pengirim_hash', $rawPaged);
        $this->assertStringNotContainsString('verify_token_hash', $rawPaged);
        $this->assertStringNotContainsString('secret-token-1', $rawPaged);

        // Pagination bounds validation -> 422 VALIDATION_ERROR
        $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?per_page=51')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?per_page=0')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?page=0')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?page=100001')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penyedia/'.$penyedia->public_id.'?page=999999999999999999')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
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
            'nama' => "Paket Uji Penyedia {$kode}",
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => 950000000.00,
            'nilai_kontrak' => 900000000.00,
            'status' => StatusPaket::Aktif,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'jadwal_mulai' => '2026-01-10',
            'jadwal_selesai' => '2026-12-31',
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => "https://lpse.surabaya.go.id/eproc4/lelang/{$kode}/pengumumanlelang",
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', $kode),
        ], $overrides));
    }
}
