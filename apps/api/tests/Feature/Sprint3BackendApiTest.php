<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Temuan\Rules\AddendumPerpanjanganRule;
use App\Domain\Temuan\Rules\BelanjaTanpaPaketRule;
use App\Domain\Temuan\Rules\HargaDiAtasAcuanRule;
use App\Domain\Temuan\Rules\PaguNaikPascaPengumumanRule;
use App\Domain\Temuan\Rules\PenyediaBaruMenangBesarRule;
use App\Domain\Temuan\Services\TemuanEngine;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Sprint3BackendApiTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_WORDS = ['korupsi', 'korup', 'fiktif', 'curang', 'mark-up', 'markup', 'mangkrak'];

    /**
     * @return array{wilayah: Wilayah, instansi: Instansi, paket: Paket, penyedia: Penyedia, kegiatan: Kegiatan}
     */
    private function seedBaseFixtures(): array
    {
        $wilayah = Wilayah::query()->create([
            'kode_bps' => '3578',
            'nama' => 'Kota Surabaya',
            'tipe' => 'kabupaten',
        ]);

        $instansi = Instansi::query()->create([
            'nama' => 'Dinas PU Kota Surabaya',
            'nama_normalized' => 'dinas pu kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $wilayah->id,
            'domain_email' => 'surabaya.go.id',
        ]);

        $sumber = SumberDana::query()->firstOrCreate(
            ['kode' => 'APBD_KABKOTA'],
            ['nama' => 'APBD Kab/Kota', 'tipe' => 'daerah'],
        );

        $program = Program::query()->create([
            'instansi_id' => $instansi->id,
            'wilayah_id' => $wilayah->id,
            'tahun' => 2026,
            'kode' => 'PRG-SBY-01',
            'nama' => 'Program Infrastruktur Jalan',
            'pagu' => 20000000000.00,
            'sumber_dana_id' => $sumber->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id',
            'diambil_pada' => now(),
        ]);

        $kegiatan = Kegiatan::query()->create([
            'program_id' => $program->id,
            'kode' => 'KEG-SBY-01',
            'nama' => 'Pembangunan Jalan Lingkar',
            'pagu' => 15000000000.00,
            'jenis' => JenisKegiatan::Proyek,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id',
            'diambil_pada' => now(),
        ]);

        $paket = Paket::query()->create([
            'lpse_kode' => 'spse_surabaya',
            'kode_paket' => '99001122',
            'kode_rup' => '68112233',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Jalan Raya Surabaya',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 6000000000.00,
            'hps' => 5900000000.00,
            'nilai_kontrak' => 5800000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'kegiatan_id' => $kegiatan->id,
            'sumber_dana_id' => $sumber->id,
            'satker' => 'Dinas PU Bina Marga Surabaya',
            'lokasi_text' => 'Kota Surabaya',
            'wilayah_id' => $wilayah->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'jadwal_mulai' => '2026-02-01',
            'jadwal_selesai' => '2026-11-30',
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://spse.inaproc.id/surabaya/lelang/99001122/pengumumanlelang',
            'pertama_dilihat' => now()->subDays(10),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', '99001122'),
        ]);

        $penyedia = Penyedia::query()->create([
            'nama' => 'PT Konstruksi Baru Nusantara',
            'nama_normalized' => 'pt konstruksi baru nusantara',
            'bentuk_usaha' => 'PT',
            'wilayah_id' => $wilayah->id,
            'tanggal_berdiri' => '2025-10-01',
        ]);

        return compact('wilayah', 'instansi', 'paket', 'penyedia', 'kegiatan');
    }

    public function test_five_remaining_findings_rules_trigger_with_strictly_neutral_titles(): void
    {
        $fx = $this->seedBaseFixtures();
        $paket = $fx['paket'];
        $penyedia = $fx['penyedia'];

        // 1. Trigger HargaDiAtasAcuanRule
        $hargaAcuanId = DB::table('harga_acuan')->insertGetId([
            'wilayah_id' => $fx['wilayah']->id,
            'tahun' => 2026,
            'kode' => 'SHBJ-ASP-01',
            'uraian' => 'Aspal Hotmix AC-WC',
            'uraian_normalized' => 'aspal hotmix ac wc',
            'satuan' => 'ton',
            'harga' => 1500000.00,
            'jenis_acuan' => 'shbj_daerah',
            'sumber_url' => 'https://surabaya.go.id',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $rabItemId = DB::table('rab_item')->insertGetId([
            'paket_id' => $paket->id,
            'kode' => 'SHBJ-ASP-01',
            'uraian' => 'Aspal Hotmix AC-WC',
            'uraian_normalized' => 'aspal hotmix ac wc',
            'satuan' => 'ton',
            'volume' => 100.00,
            'harga_satuan' => 2100000.00,
            'jumlah' => 210000000.00,
            'provenance_label' => ProvenanceLabel::Portal->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rab_perbandingan')->insert([
            'rab_item_id' => $rabItemId,
            'harga_acuan_id' => $hargaAcuanId,
            'match_method' => 'kode_eksak',
            'match_score' => 1.000,
            'selisih_rupiah' => 600000.00,
            'selisih_pct' => 40.00,
            'toleransi_pct' => 15.00,
            'di_atas_acuan' => true,
            'dihitung_pada' => now(),
        ]);

        // 2. Trigger AddendumPerpanjanganRule + 5. PenyediaBaruMenangBesarRule
        $baseKontrak = Kontrak::query()->create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => 'KTR-01',
            'nilai' => 5800000000.00,
            'tanggal_ttd' => '2026-02-15',
            'tanggal_mulai' => '2026-02-20',
            'tanggal_selesai' => '2026-09-30',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);
        Kontrak::query()->create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => 'KTR-01-ADD1',
            'nilai' => 5950000000.00,
            'tanggal_ttd' => '2026-08-01',
            'tanggal_mulai' => '2026-02-20',
            'tanggal_selesai' => '2026-12-15',
            'addendum_dari' => $baseKontrak->id,
            'alasan_addendum' => 'Penyesuaian volume drainase',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        // 3. Trigger PaguNaikPascaPengumumanRule
        Snapshot::query()->create([
            'paket_id' => $paket->id,
            'raw_archive_key' => 'spse_surabaya/2026/01/01/snap1.html',
            'hash_konten' => hash('sha256', 'snap1'),
            'payload' => ['pagu' => 5000000000],
            'diff' => null,
            'changed_fields' => [],
            'diambil_pada' => now()->subDays(20),
        ]);
        Snapshot::query()->create([
            'paket_id' => $paket->id,
            'raw_archive_key' => 'spse_surabaya/2026/02/01/snap2.html',
            'hash_konten' => hash('sha256', 'snap2'),
            'payload' => ['pagu' => 6000000000],
            'diff' => ['pagu' => ['before' => 5000000000, 'after' => 6000000000]],
            'changed_fields' => ['pagu'],
            'diambil_pada' => now()->subDays(5),
        ]);

        // 4. BelanjaTanpaPaketRule is already triggered because kegiatan pagu = 15M vs paket pagu = 6M (60% gap!)

        $engine = new TemuanEngine([
            new HargaDiAtasAcuanRule,
            new AddendumPerpanjanganRule,
            new PaguNaikPascaPengumumanRule,
            new BelanjaTanpaPaketRule,
            new PenyediaBaruMenangBesarRule,
        ]);

        $results = $engine->evaluatePaket($paket);
        $jenisValues = array_map(static fn ($t): string => $t->jenis->value, $results);

        $this->assertContains(JenisTemuan::HargaDiAtasAcuan->value, $jenisValues);
        $this->assertContains(JenisTemuan::AddendumPerpanjangan->value, $jenisValues);
        $this->assertContains(JenisTemuan::PaguNaikPascaPengumuman->value, $jenisValues);
        $this->assertContains(JenisTemuan::BelanjaTanpaPaket->value, $jenisValues);
        $this->assertContains(JenisTemuan::PenyediaBaruMenangBesar->value, $jenisValues);

        foreach ($results as $t) {
            $lower = strtolower((string) $t->judul_netral);
            foreach (self::FORBIDDEN_WORDS as $word) {
                $this->assertStringNotContainsString($word, $lower);
            }
        }
    }

    public function test_timeline_perubahan_and_sandboxed_html_archive_endpoints(): void
    {
        Storage::fake('minio_archives');
        $fx = $this->seedBaseFixtures();

        $key = 'spse_surabaya/2026/12/08/sample.html';
        Storage::disk('minio_archives')->put($key, '<html><body><h1>Arsip SPSE</h1><script>alert(1)</script></body></html>');

        $snap = Snapshot::query()->create([
            'paket_id' => $fx['paket']->id,
            'raw_archive_key' => $key,
            'hash_konten' => hash('sha256', 'sample'),
            'payload' => ['pagu' => 6000000000],
            'diff' => ['pagu' => ['before' => 5000000000, 'after' => 6000000000]],
            'changed_fields' => ['pagu'],
            'diambil_pada' => now(),
        ]);

        $this->getJson("/api/v1/paket/{$fx['paket']->public_id}/perubahan")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.snapshot_id', $snap->id);

        $this->getJson('/api/v1/perubahan?wilayah=3578&field=pagu&tahun=2026')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.paket_public_id', (string) $fx['paket']->public_id);

        $archiveResp = $this->get("/api/v1/arsip/{$snap->id}");
        $archiveResp->assertOk()
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('Arsip SPSE', false);
    }

    public function test_watermarked_citizen_report_upload_dedupe_and_listing(): void
    {
        Storage::fake('minio_reports');
        $fx = $this->seedBaseFixtures();

        // Create real 32x32 PNG bytes via GD
        $img = imagecreatetruecolor(64, 64);
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $file = UploadedFile::fake()->createWithContent('lapangan.png', $pngBytes);

        $createResp = $this->post("/api/v1/paket/{$fx['paket']->public_id}/laporan", [
            'jenis' => 'kondisi_lapangan',
            'status_lapangan' => 'berjalan',
            'catatan' => 'Pekerjaan pengaspalan sedang berlangsung di segmen timur.',
            'lat' => -7.2575,
            'lng' => 112.7521,
            'foto' => [$file],
        ], ['Accept' => 'application/json']);

        $createResp->assertCreated()
            ->assertJsonPath('data.label_verifikasi', 'Laporan warga — belum diverifikasi')
            ->assertJsonPath('data.foto.0.watermarked', true);

        // Duplicate photo SHA-256 on same package must be rejected with 409
        $dupFile = UploadedFile::fake()->createWithContent('lapangan_copy.png', $pngBytes);
        $this->post("/api/v1/paket/{$fx['paket']->public_id}/laporan", [
            'jenis' => 'kondisi_lapangan',
            'catatan' => 'Mengirim ulang foto yang sama untuk pengujian duplikasi.',
            'foto' => [$dupFile],
        ], ['Accept' => 'application/json'])->assertStatus(409);

        // Fake non-image bytes with .jpg extension must be rejected with 422
        $badFile = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "not an image";');
        $this->post("/api/v1/paket/{$fx['paket']->public_id}/laporan", [
            'jenis' => 'pertanyaan',
            'catatan' => 'Mengirim berkas bukan gambar untuk menguji validasi magic bytes.',
            'foto' => [$badFile],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->getJson("/api/v1/paket/{$fx['paket']->public_id}/laporan")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.label_verifikasi', 'Laporan warga — belum diverifikasi');
    }

    public function test_ppid_lifecycle_working_days_and_pdf_generation(): void
    {
        $fx = $this->seedBaseFixtures();

        // Add a national holiday on Wednesday 2026-08-19 so deadline skips it
        DB::table('hari_libur')->insert([
            'tanggal' => '2026-08-19',
            'keterangan' => 'Hari Libur Uji',
        ]);

        $create = $this->postJson('/api/v1/ppid', [
            'paket_public_id' => (string) $fx['paket']->public_id,
            'dokumen_diminta' => ['Rincian Anggaran Biaya (RAB)', 'Salinan Kontrak'],
            'isi_permintaan' => 'Mohon salinan dokumen RAB dan kontrak untuk paket rehabilitasi jalan.',
        ])->assertCreated();

        $token = (string) $create->json('data.token');
        $this->assertNotEmpty($token);

        // Mark sent on Monday 2026-08-17 -> 10 working days skipping weekend + 2026-08-19 = Tuesday 2026-09-01
        $this->patchJson("/api/v1/ppid/{$token}/kirim", [
            'tanggal_kirim' => '2026-08-17',
        ])->assertOk()
            ->assertJsonPath('data.status', 'terkirim')
            ->assertJsonPath('data.tenggat_awal', '2026-09-01')
            ->assertJsonPath('data.tenggat_perpanjangan', '2026-09-10');

        $pdfResp = $this->get("/api/v1/ppid/{$token}/pdf");
        $pdfResp->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $pdfResp->getContent());

        $kebResp = $this->get("/api/v1/ppid/{$token}/keberatan-pdf");
        $kebResp->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $kebResp->getContent());

        $this->postJson("/api/v1/ppid/{$token}/jawaban", [
            'judul_dokumen' => 'Jawaban Resmi PPID Dinas PU Surabaya',
            'url_dokumen' => 'https://ppid.surabaya.go.id/doc/123.pdf',
        ])->assertOk()
            ->assertJsonPath('data.status', 'dijawab')
            ->assertJsonPath('data.jawaban_dokumen.judul', 'Jawaban Resmi PPID Dinas PU Surabaya');
    }

    public function test_tanggapan_resmi_transparansi_and_ekspor_endpoints(): void
    {
        $fx = $this->seedBaseFixtures();

        // Reject non-.go.id email
        $this->postJson('/api/v1/tanggapan-resmi/request-verify', [
            'email' => 'user@gmail.com',
            'instansi_id' => $fx['instansi']->id,
            'objek_tipe' => 'paket',
            'objek_id' => (string) $fx['paket']->public_id,
        ])->assertStatus(422);

        // Accept matching .go.id email
        $req = $this->postJson('/api/v1/tanggapan-resmi/request-verify', [
            'email' => 'ppid@surabaya.go.id',
            'instansi_id' => $fx['instansi']->id,
            'objek_tipe' => 'paket',
            'objek_id' => (string) $fx['paket']->public_id,
        ])->assertStatus(202);

        $verifyToken = (string) $req->json('meta.verify_token');
        $this->assertNotEmpty($verifyToken);

        $this->postJson('/api/v1/tanggapan-resmi', [
            'verify_token' => $verifyToken,
            'isi' => 'Klarifikasi resmi: dokumen adendum sedang dalam proses unggah ke portal LPSE.',
        ])->assertCreated()
            ->assertJsonPath('data.verifikasi', 'domain');

        $this->getJson('/api/v1/transparansi/batasan-data?tahun=2026')
            ->assertOk()
            ->assertJsonPath('data.ringkasan_kelengkapan.total_paket', 1);

        $this->getJson('/api/v1/transparansi/papan-keterbukaan?tahun=2026')
            ->assertOk()
            ->assertJsonStructure(['data' => ['tahun', 'provinsi', 'statistik_ppid']]);

        $this->getJson('/api/v1/ekspor/3578/2026.json')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.kode_paket', '99001122');

        $csvResp = $this->get('/api/v1/ekspor/3578/2026.csv');
        $csvResp->assertOk();
        $csvContent = $csvResp->streamedContent();
        $this->assertStringContainsString('99001122', $csvContent);

        // Paket detail must expose verified tanggapan_resmi without email hash
        $this->getJson("/api/v1/paket/{$fx['paket']->public_id}")
            ->assertOk()
            ->assertJsonPath('data.tanggapan_resmi.0.verifikasi', 'domain')
            ->assertJsonPath('data.tanggapan_resmi.0.instansi_nama', 'Dinas PU Kota Surabaya');

        // Web Push Langganan subscribe & unsubscribe
        $sub = $this->postJson('/api/v1/langganan', [
            'push_endpoint' => 'https://fcm.googleapis.com/fcm/send/example-token-123',
            'push_keys' => [
                'p256dh' => 'BExampleKey1234567890',
                'auth' => 'ExampleAuthSecret123',
            ],
            'frekuensi' => 'mingguan',
            'filter' => ['wilayah' => '3578'],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'aktif');

        $unsubToken = (string) $sub->json('data.unsubscribe_token');
        $this->assertNotEmpty($unsubToken);

        $this->deleteJson("/api/v1/langganan/{$unsubToken}")
            ->assertOk()
            ->assertJsonPath('data.status', 'berhenti');
    }
}
