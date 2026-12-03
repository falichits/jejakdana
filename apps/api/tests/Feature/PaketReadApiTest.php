<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\JadwalTahap;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Pembayaran;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaketReadApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_paket_index_filters_recursively_by_wilayah_and_five_url_pills(): void
    {
        $this->seed();

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $tegalsari = Wilayah::query()->where('kode_bps', '357805')->firstOrFail();
        $sidoarjo = Wilayah::query()->where('kode_bps', '3515')->firstOrFail();

        $apbdKabkota = SumberDana::query()->where('kode', 'APBD_KABKOTA')->firstOrFail();
        $apbn = SumberDana::query()->where('kode', 'APBN')->firstOrFail();

        $instansiSby = Instansi::create([
            'nama' => 'Dinas Sumber Daya Air dan Bina Marga Kota Surabaya',
            'nama_normalized' => 'dinas sumber daya air dan bina marga kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $instansiSda = Instansi::create([
            'nama' => 'Dinas Pekerjaan Umum Kabupaten Sidoarjo',
            'nama_normalized' => 'dinas pekerjaan umum kabupaten sidoarjo',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $sidoarjo->id,
        ]);

        // Program -> Kegiatan hierarchy so package 2 matches dana via kegiatan.program.sumberDana
        $programApbd = Program::create([
            'instansi_id' => $instansiSby->id,
            'wilayah_id' => $surabaya->id,
            'tahun' => 2026,
            'kode' => 'PRG-SBY-01',
            'nama' => 'Program Penyelenggaraan Jalan Surabaya',
            'pagu' => 10000000000.00,
            'sumber_dana_id' => $apbdKabkota->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026',
            'diambil_pada' => now(),
        ]);

        $kegiatanProyek = Kegiatan::create([
            'program_id' => $programApbd->id,
            'kode' => 'KEG-SBY-01',
            'nama' => 'Pembangunan Saluran Drainase Jalan',
            'pagu' => 3000000000.00,
            'jenis' => JenisKegiatan::Proyek,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/keg-01',
            'diambil_pada' => now(),
        ]);

        // 1. MATCHES: Rungkut (357803), 2026, APBD_KABKOTA, konstruksi, aktif, active prioritas temuan
        $matchRungkut = $this->createPaket([
            'kode_paket' => 'PKT-MATCH-01',
            'tahun' => 2026,
            'nama' => 'Peningkatan Jalan Raya Rungkut Madya',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 2500000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $rungkut->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
        ]);
        $this->createTemuan($matchRungkut, TingkatTemuan::Prioritas, true);

        // 2. MATCHES via recursive child Tegalsari (357805) + dana fallback via kegiatan->program->sumber_dana
        $matchTegalsari = $this->createPaket([
            'kode_paket' => 'PKT-MATCH-02',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Drainase Kecamatan Tegalsari',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1800000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'kegiatan_id' => $kegiatanProyek->id,
            'sumber_dana_id' => null,
            'wilayah_id' => $tegalsari->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
        ]);
        $this->createTemuan($matchTegalsari, TingkatTemuan::Prioritas, true);

        // 3. EXCLUDED: Sidoarjo (3515) even though all 5 other pills match
        $sidoarjoPaket = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-WIL',
            'tahun' => 2026,
            'nama' => 'Perbaikan Jembatan Sidoarjo',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 3200000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSda->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $sidoarjo->id,
        ]);
        $this->createTemuan($sidoarjoPaket, TingkatTemuan::Prioritas, true);

        // 4. EXCLUDED: wrong tahun (2025)
        $wrongYear = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-THN',
            'tahun' => 2025,
            'nama' => 'Peningkatan Jalan Rungkut 2025',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 2200000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $rungkut->id,
        ]);
        $this->createTemuan($wrongYear, TingkatTemuan::Prioritas, true);

        // 5. EXCLUDED: wrong dana (APBN)
        $wrongDana = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-DANA',
            'tahun' => 2026,
            'nama' => 'Proyek Jalan Nasional Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 2100000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbn->id,
            'wilayah_id' => $rungkut->id,
        ]);
        $this->createTemuan($wrongDana, TingkatTemuan::Prioritas, true);

        // 6. EXCLUDED: wrong jenis (barang)
        $wrongJenis = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-JNS',
            'tahun' => 2026,
            'nama' => 'Pengadaan Aspal Coldmix',
            'jenis' => JenisPaket::Barang,
            'pagu' => 900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $rungkut->id,
        ]);
        $this->createTemuan($wrongJenis, TingkatTemuan::Prioritas, true);

        // 7. EXCLUDED: wrong status (selesai)
        $wrongStatus = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-STS',
            'tahun' => 2026,
            'nama' => 'Trotoar Selesai Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 1100000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $rungkut->id,
        ]);
        $this->createTemuan($wrongStatus, TingkatTemuan::Prioritas, true);

        // 8. EXCLUDED: prioritas temuan is inactive (is_active = false)
        $inactiveTemuanPaket = $this->createPaket([
            'kode_paket' => 'PKT-EXCL-INACT',
            'tahun' => 2026,
            'nama' => 'Jalan Rungkut Temuan Nonaktif',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 1900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiSby->id,
            'sumber_dana_id' => $apbdKabkota->id,
            'wilayah_id' => $rungkut->id,
        ]);
        $this->createTemuan($inactiveTemuanPaket, TingkatTemuan::Prioritas, false);

        $response = $this->getJson(
            '/api/v1/paket?wilayah=3578&tahun=2026&dana=APBD_KABKOTA&jenis=konstruksi&status=aktif&tingkat_temuan=prioritas'
        );

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.public_id', (string) $matchRungkut->public_id)
            ->assertJsonPath('data.1.public_id', (string) $matchTegalsari->public_id)
            ->assertJsonPath('data.0.pagu', '2500000000.00')
            ->assertJsonPath('data.0.wilayah.kode_bps', '357803')
            ->assertJsonPath('data.1.wilayah.kode_bps', '357805')
            ->assertJsonPath('data.1.sumber_dana.kode', 'APBD_KABKOTA')
            ->assertJsonPath('meta.pagination.page', 1)
            ->assertJsonPath('meta.pagination.per_page', 20)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'public_id',
                        'kode_paket',
                        'lpse_kode',
                        'tahun',
                        'nama',
                        'jenis',
                        'metode',
                        'status',
                        'pagu',
                        'hps',
                        'nilai_kontrak',
                        'jadwal_mulai',
                        'jadwal_selesai',
                        'wilayah' => ['kode_bps', 'nama', 'tipe'],
                        'instansi' => ['id', 'nama', 'tipe'],
                        'sumber_dana' => ['kode', 'nama'],
                        'temuan_summary' => ['total_active', 'highest_tingkat', 'prioritas_count', 'perhatian_count', 'info_count'],
                        'provenance' => ['label', 'sumber_url', 'diambil_pada'],
                    ],
                ],
                'meta' => [
                    'pagination' => ['page', 'per_page', 'total', 'last_page'],
                    'filters_applied',
                ],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        // Sequential integer paket.id must never be exposed on list items
        $this->assertArrayNotHasKey('id', $response->json('data.0'));
        $this->assertArrayNotHasKey('id', $response->json('data.1'));

        // Case-insensitive dana filter matches identically
        $this->getJson('/api/v1/paket?wilayah=3578&tahun=2026&dana=apbd_kabkota&jenis=konstruksi&status=aktif&tingkat_temuan=prioritas')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Zero-trust validation returns 422 JSON for bad query parameters
        $this->getJson('/api/v1/paket?jenis=invalid')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/paket?per_page=100')->assertStatus(422);
        $this->getJson('/api/v1/paket?page=100001')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/paket?page=999999999999999999')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/paket?tahun=1999')->assertStatus(422);
        $this->getJson('/api/v1/paket?min_pagu=-1')->assertStatus(422);
        $this->getJson('/api/v1/paket?sort=unknown')->assertStatus(422);
    }

    public function test_paket_show_returns_four_separate_financial_blocks_with_null_not_zero_when_missing(): void
    {
        $this->seed();

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Perumahan Rakyat Kota Surabaya',
            'nama_normalized' => 'dinas perumahan rakyat kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
            'ppid_email' => 'ppid@surabaya.go.id',
        ]);

        $penyediaA = Penyedia::create([
            'nama' => 'CV Karya Maju Surabaya',
            'nama_normalized' => 'cv karya maju surabaya',
            'npwp_hmac' => hash_hmac('sha256', '012345678901234', 'test-pepper'),
            'bentuk_usaha' => 'CV',
            'alamat' => 'Jl. Rungkut Industri No. 12, Surabaya',
            'wilayah_id' => $rungkut->id,
        ]);

        // Package A: pagu & hps present, nilai_kontrak = null, 0 pembayaran rows
        $paketA = $this->createPaket([
            'kode_paket' => 'PKT-FIN-A',
            'tahun' => 2026,
            'nama' => 'Pembangunan Gedung Kelurahan Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1500000000.00,
            'hps' => 1420000000.00,
            'nilai_kontrak' => null,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'ppk_inisial' => 'B.S.',
        ]);

        Peserta::create([
            'paket_id' => $paketA->id,
            'penyedia_id' => $penyediaA->id,
            'harga_penawaran' => 1400000000.00,
            'harga_terkoreksi' => 1400000000.00,
            'hasil_kualifikasi' => 'Lulus',
            'menang' => true,
        ]);

        $responseA = $this->getJson('/api/v1/paket/'.$paketA->public_id);

        $responseA->assertOk()
            ->assertJsonPath('data.public_id', (string) $paketA->public_id)
            ->assertJsonPath('data.ppk_inisial', 'B.S.')
            ->assertJsonPath('data.anggaran.pagu.nilai', '1500000000.00')
            ->assertJsonPath('data.anggaran.pagu.provenance.label', 'portal')
            ->assertJsonPath('data.anggaran.pagu.can_request_ppid', false)
            ->assertJsonPath('data.anggaran.hps.nilai', '1420000000.00')
            ->assertJsonPath('data.anggaran.hps.provenance.label', 'portal')
            ->assertJsonPath('data.anggaran.hps.can_request_ppid', false)
            ->assertJsonPath('data.anggaran.nilai_kontrak.nilai', null)
            ->assertJsonPath('data.anggaran.nilai_kontrak.provenance.label', 'belum_tersedia')
            ->assertJsonPath('data.anggaran.nilai_kontrak.provenance.sumber_url', null)
            ->assertJsonPath('data.anggaran.nilai_kontrak.provenance.diambil_pada', null)
            ->assertJsonPath('data.anggaran.nilai_kontrak.can_request_ppid', true)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.nilai', null)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.provenance.label', 'belum_tersedia')
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.provenance.sumber_url', null)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.provenance.diambil_pada', null)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.can_request_ppid', true)
            ->assertJsonPath('data.anggaran.sisa_kontrak', null)
            ->assertJsonPath('data.anggaran.progres_fisik_pct', null)
            ->assertJsonPath('data.penyedia_pemenang.public_id', (string) $penyediaA->public_id)
            ->assertJsonPath('data.penyedia_pemenang.nama', 'CV Karya Maju Surabaya');

        // Zero sequential ID and zero NPWP/npwp_hmac exposure
        $this->assertArrayNotHasKey('id', $responseA->json('data'));
        $winnerA = $responseA->json('data.penyedia_pemenang');
        $this->assertIsArray($winnerA);
        $this->assertArrayNotHasKey('id', $winnerA);
        $this->assertArrayNotHasKey('npwp_hmac', $winnerA);
        $this->assertArrayNotHasKey('npwp', $winnerA);
        $this->assertStringNotContainsString('npwp_hmac', (string) $responseA->getContent());

        // Package B: nilai_kontrak + open kontrak doc + 2 pembayaran rows
        $penyediaB = Penyedia::create([
            'nama' => 'PT Konstruksi Nusantara',
            'nama_normalized' => 'pt konstruksi nusantara',
            'npwp_hmac' => hash_hmac('sha256', '998877665544332', 'test-pepper'),
            'bentuk_usaha' => 'PT',
            'wilayah_id' => $rungkut->id,
        ]);

        $paketB = $this->createPaket([
            'kode_paket' => 'PKT-FIN-B',
            'tahun' => 2026,
            'nama' => 'Pembangunan Jembatan Penyeberangan Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 5000000000.00,
            'hps' => 4950000000.00,
            'nilai_kontrak' => 4900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
            'ppk_inisial' => 'A.R.',
        ]);

        $kontrakDoc = Dokumen::create([
            'paket_id' => $paketB->id,
            'tipe' => 'kontrak',
            'judul' => 'Surat Perjanjian Kontrak Jembatan Rungkut',
            'url_asli' => 'https://lpse.surabaya.go.id/dokumen/kontrak-b.pdf',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => CarbonImmutable::parse('2026-03-10T09:00:00+07:00'),
        ]);

        $kontrakB = Kontrak::create([
            'paket_id' => $paketB->id,
            'penyedia_id' => $penyediaB->id,
            'nomor' => '050/KTR-PU/2026',
            'nilai' => 4900000000.00,
            'tanggal_ttd' => '2026-03-10',
            'tanggal_mulai' => '2026-03-15',
            'tanggal_selesai' => '2026-10-15',
            'sumber_dokumen_id' => $kontrakDoc->id,
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        Pembayaran::create([
            'kontrak_id' => $kontrakB->id,
            'termin' => 'Termin 1',
            'tanggal' => '2026-04-20',
            'nilai' => 1200000000.00,
            'progres_fisik_pct' => 30.00,
            'provenance_label' => ProvenanceLabel::Resmi,
            'status_verifikasi' => 'resmi',
        ]);

        Pembayaran::create([
            'kontrak_id' => $kontrakB->id,
            'termin' => 'Termin 2',
            'tanggal' => '2026-07-15',
            'nilai' => 2000000000.00,
            'progres_fisik_pct' => 68.00,
            'provenance_label' => ProvenanceLabel::Resmi,
            'status_verifikasi' => 'resmi',
        ]);

        $responseB = $this->getJson('/api/v1/paket/'.$paketB->public_id);

        $responseB->assertOk()
            ->assertJsonPath('data.anggaran.nilai_kontrak.nilai', '4900000000.00')
            ->assertJsonPath('data.anggaran.nilai_kontrak.provenance.label', 'resmi')
            ->assertJsonPath('data.anggaran.nilai_kontrak.can_request_ppid', false)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.nilai', '3200000000.00')
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.provenance.label', 'resmi')
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.can_request_ppid', false)
            ->assertJsonPath('data.anggaran.sisa_kontrak', '1700000000.00')
            ->assertJsonPath('data.anggaran.progres_fisik_pct', 68.0)
            ->assertJsonPath('data.penyedia_pemenang.public_id', (string) $penyediaB->public_id)
            ->assertJsonPath('data.penyedia_pemenang.nama', 'PT Konstruksi Nusantara');

        $this->assertStringContainsString('"progres_fisik_pct":68.0', (string) $responseB->getContent());
        $this->assertStringContainsString('"meta":{}', (string) $responseB->getContent());
        $this->assertStringNotContainsString('npwp_hmac', (string) $responseB->getContent());
    }

    public function test_paket_show_rejects_non_uuid_and_unknown_uuid_with_404(): void
    {
        $this->getJson('/api/v1/paket/123')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PAKET_NOT_FOUND');

        $this->getJson('/api/v1/paket/not-a-uuid')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PAKET_NOT_FOUND');

        $this->getJson('/api/v1/paket/123/dokumen')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PAKET_NOT_FOUND');

        $this->getJson('/api/v1/paket/00000000-0000-4000-8000-000000000000')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PAKET_NOT_FOUND');

        $this->getJson('/api/v1/paket/00000000-0000-4000-8000-000000000000/dokumen')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PAKET_NOT_FOUND');
    }

    public function test_paket_dokumen_includes_missing_kontrak_and_rab_placeholders(): void
    {
        $this->seed();

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Pendidikan Kota Surabaya',
            'nama_normalized' => 'dinas pendidikan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        $paket = $this->createPaket([
            'kode_paket' => 'PKT-DOK-01',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Ruang Kelas SDN Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'pagu' => 800000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $pengumuman = Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'pengumuman',
            'judul' => 'Pengumuman Lelang Rehab SDN Rungkut',
            'url_asli' => 'https://lpse.surabaya.go.id/eproc4/lelang/dok-01',
            'mime_type' => 'application/pdf',
            'ukuran_bytes' => 102400,
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Portal,
            'diambil_pada' => CarbonImmutable::parse('2026-02-15T10:00:00+07:00'),
        ]);

        $response = $this->getJson('/api/v1/paket/'.$paket->public_id.'/dokumen');

        $response->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $pengumuman->id)
            ->assertJsonPath('data.0.tipe', 'pengumuman')
            ->assertJsonPath('data.0.status_akses', 'terbuka')
            ->assertJsonPath('data.0.can_request_ppid', false)
            ->assertJsonPath('data.1.id', null)
            ->assertJsonPath('data.1.tipe', 'kontrak')
            ->assertJsonPath('data.1.judul', 'Dokumen Kontrak')
            ->assertJsonPath('data.1.status_akses', 'tidak_tersedia')
            ->assertJsonPath('data.1.provenance_label', 'belum_tersedia')
            ->assertJsonPath('data.1.url_asli', null)
            ->assertJsonPath('data.1.diambil_pada', null)
            ->assertJsonPath('data.1.can_request_ppid', true)
            ->assertJsonPath('data.2.id', null)
            ->assertJsonPath('data.2.tipe', 'rab')
            ->assertJsonPath('data.2.judul', 'Rincian Anggaran Biaya (RAB)')
            ->assertJsonPath('data.2.status_akses', 'tidak_tersedia')
            ->assertJsonPath('data.2.provenance_label', 'belum_tersedia')
            ->assertJsonPath('data.2.url_asli', null)
            ->assertJsonPath('data.2.diambil_pada', null)
            ->assertJsonPath('data.2.can_request_ppid', true)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.tersedia_count', 1)
            ->assertJsonPath('meta.perlu_ppid_count', 2)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'tipe',
                        'judul',
                        'status_akses',
                        'provenance_label',
                        'url_asli',
                        'diambil_pada',
                        'can_request_ppid',
                    ],
                ],
                'meta' => [
                    'paket' => ['public_id', 'kode_paket', 'nama'],
                    'total',
                    'tersedia_count',
                    'perlu_ppid_count',
                ],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        // Package that ALREADY has kontrak (perlu_permohonan) and rab (terbuka) must NOT duplicate placeholders
        $paketComplete = $this->createPaket([
            'kode_paket' => 'PKT-DOK-02',
            'tahun' => 2026,
            'nama' => 'Pengadaan Meubelair Sekolah',
            'jenis' => JenisPaket::Barang,
            'pagu' => 450000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        Dokumen::create([
            'paket_id' => $paketComplete->id,
            'tipe' => 'kontrak',
            'judul' => 'Kontrak Meubelair (Lampiran Perlu Permohonan)',
            'status_akses' => StatusAksesDokumen::PerluPermohonan,
            'provenance_label' => ProvenanceLabel::Portal,
            'diambil_pada' => now(),
        ]);

        Dokumen::create([
            'paket_id' => $paketComplete->id,
            'tipe' => 'rab',
            'judul' => 'RAB Meubelair Terbuka',
            'url_asli' => 'https://lpse.surabaya.go.id/dok/rab-02.pdf',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        $this->getJson('/api/v1/paket/'.$paketComplete->public_id.'/dokumen')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.tipe', 'kontrak')
            ->assertJsonPath('data.0.can_request_ppid', true)
            ->assertJsonPath('data.1.tipe', 'rab')
            ->assertJsonPath('data.1.can_request_ppid', false);
    }

    public function test_paket_index_supports_metode_min_pagu_sorting_and_pagination(): void
    {
        $this->seed();

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Kesehatan Kota Surabaya',
            'nama_normalized' => 'dinas kesehatan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        $p1 = $this->createPaket([
            'kode_paket' => 'PKT-SRT-01',
            'tahun' => 2026,
            'nama' => 'Paket Tender Kecil',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 500000000.00,
            'jadwal_selesai' => '2026-09-30',
            'terakhir_dilihat' => CarbonImmutable::parse('2026-05-01T08:00:00Z'),
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $p2 = $this->createPaket([
            'kode_paket' => 'PKT-SRT-02',
            'tahun' => 2026,
            'nama' => 'Paket Tender Besar',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 2000000000.00,
            'jadwal_selesai' => '2026-06-15',
            'terakhir_dilihat' => CarbonImmutable::parse('2026-05-10T08:00:00Z'),
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $pNull = $this->createPaket([
            'kode_paket' => 'PKT-SRT-03',
            'tahun' => 2026,
            'nama' => 'Paket Tender Pagu & Tenggat Null',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::Tender,
            'pagu' => null,
            'jadwal_selesai' => null,
            'terakhir_dilihat' => CarbonImmutable::parse('2026-05-20T08:00:00Z'),
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $this->createPaket([
            'kode_paket' => 'PKT-SRT-04',
            'tahun' => 2026,
            'nama' => 'Paket Penunjukan Langsung',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::PenunjukanLangsung,
            'pagu' => 3000000000.00,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        // Default pagu_desc keeps NULL pagu last (not first!)
        $this->getJson('/api/v1/paket?metode=tender')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.public_id', (string) $p2->public_id)
            ->assertJsonPath('data.1.public_id', (string) $p1->public_id)
            ->assertJsonPath('data.2.public_id', (string) $pNull->public_id);

        // tenggat_asc orders earliest jadwal_selesai first, NULLS LAST
        $this->getJson('/api/v1/paket?metode=tender&sort=tenggat_asc')
            ->assertOk()
            ->assertJsonPath('data.0.public_id', (string) $p2->public_id)
            ->assertJsonPath('data.1.public_id', (string) $p1->public_id)
            ->assertJsonPath('data.2.public_id', (string) $pNull->public_id);

        // terbaru orders terakhir_dilihat DESC
        $this->getJson('/api/v1/paket?metode=tender&sort=terbaru')
            ->assertOk()
            ->assertJsonPath('data.0.public_id', (string) $pNull->public_id)
            ->assertJsonPath('data.1.public_id', (string) $p2->public_id)
            ->assertJsonPath('data.2.public_id', (string) $p1->public_id);

        // min_pagu + pagu_asc + pagination
        $this->getJson('/api/v1/paket?min_pagu=500000000&sort=pagu_asc&per_page=2&page=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.public_id', (string) $p1->public_id)
            ->assertJsonPath('data.1.public_id', (string) $p2->public_id)
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonPath('meta.pagination.per_page', 2)
            ->assertJsonPath('meta.pagination.last_page', 2);
    }

    public function test_paket_edge_cases_cover_unknown_wilayah_multi_contract_payments_and_gagal_dokumen(): void
    {
        $this->seed();

        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Perhubungan Kota Surabaya',
            'nama_normalized' => 'dinas perhubungan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $rungkut->id,
        ]);

        $penyedia = Penyedia::create([
            'nama' => 'PT Sinar Utama',
            'nama_normalized' => 'pt sinar utama',
            'npwp_hmac' => hash_hmac('sha256', '554433221100998', 'test-pepper'),
            'bentuk_usaha' => 'PT',
            'wilayah_id' => $rungkut->id,
        ]);

        // 1. Unknown valid kode_bps returns empty 200; non-numeric kode_bps returns 422
        $paketWithNoPayments = $this->createPaket([
            'kode_paket' => 'PKT-EDGE-01',
            'tahun' => 2026,
            'nama' => 'Pengadaan Marka Jalan Rungkut',
            'nilai_kontrak' => 1000000000.00,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $this->getJson('/api/v1/paket?wilayah=9999')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.pagination.total', 0);

        $this->getJson('/api/v1/paket?wilayah=abc')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 2. Contract value present without payments still yields null realisasi_pembayaran & sisa_kontrak
        $this->getJson('/api/v1/paket/'.$paketWithNoPayments->public_id)
            ->assertOk()
            ->assertJsonPath('data.anggaran.nilai_kontrak.nilai', '1000000000.00')
            ->assertJsonPath('data.anggaran.nilai_kontrak.provenance.label', 'portal')
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.nilai', null)
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.provenance.label', 'belum_tersedia')
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.can_request_ppid', true)
            ->assertJsonPath('data.anggaran.sisa_kontrak', null)
            ->assertJsonPath('data.anggaran.progres_fisik_pct', null);

        // 3. Multiple contracts (original + addendum) sum payments across all contracts and exclude inactive temuan
        $paketMulti = $this->createPaket([
            'kode_paket' => 'PKT-EDGE-02',
            'tahun' => 2026,
            'nama' => 'Pemasangan Penerangan Jalan Umum Rungkut',
            'pagu' => 2500000000.00,
            'hps' => 2400000000.00,
            'nilai_kontrak' => 2350000000.00,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $rungkut->id,
        ]);

        $kontrakAwal = Kontrak::create([
            'paket_id' => $paketMulti->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '010/KTR-DISHUB/2026',
            'nilai' => 2200000000.00,
            'tanggal_ttd' => '2026-02-01',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        $kontrakAddendum = Kontrak::create([
            'paket_id' => $paketMulti->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => '010-ADD/KTR-DISHUB/2026',
            'nilai' => 2350000000.00,
            'tanggal_ttd' => '2026-05-01',
            'addendum_dari' => $kontrakAwal->id,
            'alasan_addendum' => 'Penambahan titik tiang PJU',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        Pembayaran::create([
            'kontrak_id' => $kontrakAwal->id,
            'termin' => 'Termin 1',
            'tanggal' => '2026-03-10',
            'nilai' => 800000000.00,
            'progres_fisik_pct' => 35.50,
            'provenance_label' => ProvenanceLabel::Resmi,
            'status_verifikasi' => 'resmi',
        ]);

        Pembayaran::create([
            'kontrak_id' => $kontrakAddendum->id,
            'termin' => 'Termin 2',
            'tanggal' => '2026-06-20',
            'nilai' => 700000000.00,
            'progres_fisik_pct' => 72.25,
            'provenance_label' => ProvenanceLabel::Resmi,
            'status_verifikasi' => 'resmi',
        ]);

        JadwalTahap::create([
            'paket_id' => $paketMulti->id,
            'urutan' => 1,
            'tahap' => 'Pengumuman Pascakualifikasi',
            'mulai' => CarbonImmutable::parse('2026-01-10T08:00:00+07:00'),
            'selesai' => CarbonImmutable::parse('2026-01-20T16:00:00+07:00'),
            'perubahan_count' => 1,
        ]);

        $this->createTemuan($paketMulti, TingkatTemuan::Perhatian, true);
        Temuan::create([
            'paket_id' => $paketMulti->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu,
            'tingkat' => TingkatTemuan::Info,
            'judul_netral' => 'Riwayat temuan nonaktif',
            'detail' => ['rasio_pct' => 94.0],
            'versi_algoritma' => 'v1.0',
            'is_active' => false,
            'dihitung_pada' => now(),
        ]);

        $this->getJson('/api/v1/paket/'.$paketMulti->public_id)
            ->assertOk()
            ->assertJsonPath('data.anggaran.realisasi_pembayaran.nilai', '1500000000.00')
            ->assertJsonPath('data.anggaran.sisa_kontrak', '850000000.00')
            ->assertJsonPath('data.anggaran.progres_fisik_pct', 72.25)
            ->assertJsonCount(1, 'data.jadwal_tahap')
            ->assertJsonPath('data.jadwal_tahap.0.tahap', 'Pengumuman Pascakualifikasi')
            ->assertJsonCount(1, 'data.temuan')
            ->assertJsonPath('data.temuan.0.tingkat', 'perhatian')
            ->assertJsonPath('data.temuan_summary.total_active', 1)
            ->assertJsonPath('data.temuan_summary.highest_tingkat', 'perhatian');

        // 4. Dokumen with status_akses = gagal sets can_request_ppid = true and appends kontrak + rab placeholders
        Dokumen::create([
            'paket_id' => $paketMulti->id,
            'tipe' => 'dokumen_pemilihan',
            'judul' => 'Dokumen Pemilihan (Gagal Diambil)',
            'status_akses' => StatusAksesDokumen::Gagal,
            'provenance_label' => ProvenanceLabel::Portal,
            'diambil_pada' => now(),
        ]);

        $this->getJson('/api/v1/paket/'.$paketMulti->public_id.'/dokumen')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.status_akses', 'gagal')
            ->assertJsonPath('data.0.can_request_ppid', true)
            ->assertJsonPath('data.1.tipe', 'kontrak')
            ->assertJsonPath('data.2.tipe', 'rab')
            ->assertJsonPath('meta.tersedia_count', 0)
            ->assertJsonPath('meta.perlu_ppid_count', 3);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPaket(array $overrides): Paket
    {
        $kodePaket = (string) ($overrides['kode_paket'] ?? 'PKT-TEST');

        return Paket::create(array_merge([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => $kodePaket,
            'tahun' => 2026,
            'nama' => 'Paket Pengadaan '.$kodePaket,
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => null,
            'nilai_kontrak' => null,
            'status' => StatusPaket::Aktif,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/'.$kodePaket,
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', $kodePaket),
        ], $overrides));
    }

    private function createTemuan(Paket $paket, TingkatTemuan $tingkat, bool $isActive): Temuan
    {
        return Temuan::create([
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => $tingkat,
            'judul_netral' => 'Jadwal penyelesaian paket melampaui tenggat',
            'detail' => ['hari_terlampaui' => 7],
            'versi_algoritma' => 'v1.0',
            'is_active' => $isActive,
            'dihitung_pada' => now(),
        ]);
    }
}
