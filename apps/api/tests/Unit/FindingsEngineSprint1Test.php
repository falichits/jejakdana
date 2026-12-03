<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Temuan\Rules\TenggatTerlampauiRule;
use App\Domain\Temuan\Services\TemuanEngine;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FindingsEngineSprint1Test extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_evaluates_overdue_and_near_pagu_and_missing_docs_rules(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);

        $today = CarbonImmutable::today(config('app.timezone', 'Asia/Jakarta'));
        $paket = $this->createPaket($instansi->id, $surabaya->id, [
            'status' => StatusPaket::Aktif,
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 996000000.00,
            'jadwal_mulai' => $today->subDays(45)->format('Y-m-d'),
            'jadwal_selesai' => $today->subDays(7)->format('Y-m-d'),
        ]);

        $engine = app(TemuanEngine::class);
        $activeResults = $engine->evaluatePaket($paket);

        $this->assertCount(2, $activeResults);

        $tenggat = Temuan::query()
            ->where('paket_id', $paket->id)
            ->where('jenis', JenisTemuan::TenggatTerlampaui->value)
            ->firstOrFail();
        $this->assertSame(TingkatTemuan::Prioritas, $tenggat->tingkat);
        $this->assertTrue($tenggat->is_active);
        $this->assertSame('v1.0', $tenggat->versi_algoritma);
        $this->assertSame('Tenggat terlampaui 7 hari', $tenggat->judul_netral);
        $this->assertSame($today->subDays(7)->format('Y-m-d'), $tenggat->detail['jadwal_selesai']);
        $this->assertSame(7, $tenggat->detail['hari_terlampaui']);
        $this->assertSame('aktif', $tenggat->detail['status_paket']);

        $mendekatiPagu = Temuan::query()
            ->where('paket_id', $paket->id)
            ->where('jenis', JenisTemuan::KontrakMendekatiPagu->value)
            ->firstOrFail();
        $this->assertSame(TingkatTemuan::Info, $mendekatiPagu->tingkat);
        $this->assertTrue($mendekatiPagu->is_active);
        $this->assertSame('Nilai kontrak 99,6% dari pagu', $mendekatiPagu->judul_netral);
        $this->assertEqualsWithDelta(99.6, (float) $mendekatiPagu->detail['rasio_pct'], 0.01);

        $this->assertDatabaseMissing('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::DokumenTidakTersedia->value,
        ]);
    }

    public function test_overdue_rule_does_not_trigger_when_addendum_extends_deadline(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);
        $penyedia = $this->createPenyedia('PT Addendum Sejahtera');

        $today = CarbonImmutable::today(config('app.timezone', 'Asia/Jakarta'));
        $paket = $this->createPaket($instansi->id, $surabaya->id, [
            'status' => StatusPaket::Aktif,
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 850000000.00,
            'jadwal_mulai' => $today->subDays(60)->format('Y-m-d'),
            'jadwal_selesai' => $today->subDays(10)->format('Y-m-d'),
        ]);

        $initialKontrak = Kontrak::create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => 'KTR-001',
            'nilai' => 850000000.00,
            'tanggal_mulai' => $today->subDays(60)->format('Y-m-d'),
            'tanggal_selesai' => $today->subDays(10)->format('Y-m-d'),
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        $engine = app(TemuanEngine::class);
        $engine->evaluatePaket($paket);

        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui->value,
            'is_active' => true,
        ]);

        // Re-evaluating unchanged state must stay idempotent without duplicates
        $engine->evaluatePaket($paket);
        $this->assertSame(
            1,
            Temuan::query()
                ->where('paket_id', $paket->id)
                ->where('jenis', JenisTemuan::TenggatTerlampaui->value)
                ->count()
        );

        // Add addendum extending deadline into the future
        Kontrak::create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => 'ADD-001',
            'nilai' => 850000000.00,
            'tanggal_mulai' => $today->subDays(60)->format('Y-m-d'),
            'tanggal_selesai' => $today->addDays(15)->format('Y-m-d'),
            'addendum_dari' => $initialKontrak->id,
            'alasan_addendum' => 'Penyesuaian kondisi cuaca lapangan',
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        $afterAddendum = $engine->evaluatePaket($paket);
        $this->assertCount(0, $afterAddendum);

        $deactivated = Temuan::query()
            ->where('paket_id', $paket->id)
            ->where('jenis', JenisTemuan::TenggatTerlampaui->value)
            ->firstOrFail();
        $this->assertFalse($deactivated->is_active);
    }

    public function test_penyedia_berulang_rule_triggers_at_three_packages_in_same_wilayah(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $sidoarjo = Wilayah::query()->where('kode_bps', '3515')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);
        $penyedia = $this->createPenyedia('CV Mitra Berulang');

        $paket1 = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2024]);
        $paket2 = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2025]);
        // Win outside 3-year window (2023 when target is 2026) and win in different wilayah must not trigger 3rd
        $paketOld = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2023]);
        $paketOtherWilayah = $this->createPaket($instansi->id, $sidoarjo->id, ['tahun' => 2026]);

        foreach ([$paket1, $paket2, $paketOld, $paketOtherWilayah] as $wonPaket) {
            Peserta::create([
                'paket_id' => $wonPaket->id,
                'penyedia_id' => $penyedia->id,
                'menang' => true,
            ]);
        }

        $target2026 = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2026]);
        // Target itself is NOT won by penyedia yet; check paket2 (has only 2 wins in 2023..2025? wait 2024 & 2025 + 2023 = 3 for 2025!).
        // Check a fresh 2026 package won by penyedia2 who only has 2 wins in 2024-2026:
        $penyediaTwoWins = $this->createPenyedia('PT Dua Kemenangan');
        $twoWinA = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2025]);
        $twoWinB = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2026]);
        $outsideWin = $this->createPaket($instansi->id, $surabaya->id, ['tahun' => 2023]);
        $otherCityWin = $this->createPaket($instansi->id, $sidoarjo->id, ['tahun' => 2026]);
        foreach ([$twoWinA, $twoWinB, $outsideWin, $otherCityWin] as $p) {
            Peserta::create([
                'paket_id' => $p->id,
                'penyedia_id' => $penyediaTwoWins->id,
                'menang' => true,
            ]);
        }

        // Adding multiple kontrak rows (initial + addendum) on the same package must not fan-out count as >1 package
        $twoWinInitialKontrak = Kontrak::create([
            'paket_id' => $twoWinB->id,
            'penyedia_id' => $penyediaTwoWins->id,
            'nilai' => 400000000.00,
            'provenance_label' => ProvenanceLabel::Portal,
        ]);
        Kontrak::create([
            'paket_id' => $twoWinB->id,
            'penyedia_id' => $penyediaTwoWins->id,
            'nilai' => 420000000.00,
            'addendum_dari' => $twoWinInitialKontrak->id,
            'alasan_addendum' => 'Penyesuaian volume',
            'provenance_label' => ProvenanceLabel::Portal,
        ]);

        $engine = app(TemuanEngine::class);
        $engine->evaluatePaket($twoWinB);
        $this->assertDatabaseMissing('temuan', [
            'paket_id' => $twoWinB->id,
            'jenis' => JenisTemuan::PenyediaBerulang->value,
        ]);

        // Now give penyedia a 3rd win in Surabaya in 2024-2026 via kontrak (distinct from peserta)
        Kontrak::create([
            'paket_id' => $target2026->id,
            'penyedia_id' => $penyedia->id,
            'nilai' => 500000000.00,
            'provenance_label' => ProvenanceLabel::Portal,
        ]);

        $engine->evaluatePaket($target2026);

        $temuan = Temuan::query()
            ->where('paket_id', $target2026->id)
            ->where('jenis', JenisTemuan::PenyediaBerulang->value)
            ->firstOrFail();

        $this->assertSame(TingkatTemuan::Info, $temuan->tingkat);
        $this->assertTrue($temuan->is_active);
        $this->assertSame('Penyedia memenangkan 3 paket di wilayah ini dalam 3 tahun', $temuan->judul_netral);
        $this->assertSame($penyedia->id, $temuan->detail['penyedia_id']);
        $this->assertSame($surabaya->id, $temuan->detail['wilayah_id']);
        $this->assertSame(3, $temuan->detail['jumlah_paket_3_tahun']);
    }

    public function test_penunjukan_langsung_tinggi_rule_triggers_above_40_percent(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $engine = app(TemuanEngine::class);

        // Case A: 1 non-tender out of 3 packages (33.3%) -> must NOT trigger
        $instansiLow = $this->createInstansi($surabaya->id, 'Dinas Proporsi Rendah');
        $plLow = $this->createPaket($instansiLow->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::PenunjukanLangsung,
        ]);
        $this->createPaket($instansiLow->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::Tender,
        ]);
        $this->createPaket($instansiLow->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::Tender,
        ]);

        $engine->evaluatePaket($plLow);
        $this->assertDatabaseMissing('temuan', [
            'paket_id' => $plLow->id,
            'jenis' => JenisTemuan::PenunjukanLangsungTinggi->value,
        ]);

        // Case B: 2 non-tender out of 3 packages (66.7%) -> triggers on non-tender, not on tender
        $instansiHigh = $this->createInstansi($surabaya->id, 'Dinas Proporsi Tinggi');
        $plHigh1 = $this->createPaket($instansiHigh->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::PenunjukanLangsung,
        ]);
        $plHigh2 = $this->createPaket($instansiHigh->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::PengadaanLangsung,
        ]);
        $tenderHigh = $this->createPaket($instansiHigh->id, $surabaya->id, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::Tender,
        ]);

        $engine->evaluatePaket($plHigh1);
        $engine->evaluatePaket($plHigh2);
        $engine->evaluatePaket($tenderHigh);

        $temuan = Temuan::query()
            ->where('paket_id', $plHigh1->id)
            ->where('jenis', JenisTemuan::PenunjukanLangsungTinggi->value)
            ->firstOrFail();

        $this->assertSame(TingkatTemuan::Perhatian, $temuan->tingkat);
        $this->assertTrue($temuan->is_active);
        $this->assertSame('Proporsi pengadaan non-tender instansi mencapai 66,7%', $temuan->judul_netral);
        $this->assertSame($instansiHigh->id, $temuan->detail['instansi_id']);
        $this->assertSame(2026, $temuan->detail['tahun']);
        $this->assertSame(2, $temuan->detail['non_tender_count']);
        $this->assertSame(3, $temuan->detail['total_paket_instansi']);

        $this->assertDatabaseHas('temuan', [
            'paket_id' => $plHigh2->id,
            'jenis' => JenisTemuan::PenunjukanLangsungTinggi->value,
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('temuan', [
            'paket_id' => $tenderHigh->id,
            'jenis' => JenisTemuan::PenunjukanLangsungTinggi->value,
        ]);
    }

    public function test_dokumen_tidak_tersedia_triggers_on_selesai_without_open_kontrak_or_rab_and_clears_when_doc_added(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);

        $paket = $this->createPaket($instansi->id, $surabaya->id, [
            'status' => StatusPaket::Selesai,
            'pagu' => 900000000.00,
            'nilai_kontrak' => 800000000.00,
        ]);

        // Closed kontrak and open pengumuman do NOT satisfy open kontrak/rab requirement
        Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'kontrak',
            'judul' => 'Kontrak Belum Terbuka',
            'status_akses' => StatusAksesDokumen::PerluPermohonan,
            'provenance_label' => ProvenanceLabel::Portal,
            'diambil_pada' => now(),
        ]);
        Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'pengumuman',
            'judul' => 'Pengumuman Tender',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Portal,
            'diambil_pada' => now(),
        ]);

        $engine = app(TemuanEngine::class);
        $engine->evaluatePaket($paket);

        $temuan = Temuan::query()
            ->where('paket_id', $paket->id)
            ->where('jenis', JenisTemuan::DokumenTidakTersedia->value)
            ->firstOrFail();
        $this->assertSame(TingkatTemuan::Perhatian, $temuan->tingkat);
        $this->assertTrue($temuan->is_active);
        $this->assertSame('Dokumen kontrak dan RAB belum terpublikasi', $temuan->judul_netral);
        $this->assertSame('selesai', $temuan->detail['status_paket']);
        $this->assertSame(0, $temuan->detail['dokumen_terbuka_count']);

        // Adding open kontrak clears the finding on re-evaluation
        Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'kontrak',
            'judul' => 'Kontrak Resmi Terbuka',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        $engine->evaluatePaket($paket);

        $cleared = Temuan::query()
            ->where('paket_id', $paket->id)
            ->where('jenis', JenisTemuan::DokumenTidakTersedia->value)
            ->firstOrFail();
        $this->assertFalse($cleared->is_active);
    }

    public function test_run_findings_and_export_sprint1_check_commands(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);

        $today = CarbonImmutable::today(config('app.timezone', 'Asia/Jakarta'));

        $paketOverdue = $this->createPaket($instansi->id, $surabaya->id, [
            'nama' => '=CMD|"/C calc"!A0 Paket Uji Formula',
            'status' => StatusPaket::Aktif,
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 996000000.00,
            'jadwal_mulai' => $today->subDays(30)->format('Y-m-d'),
            'jadwal_selesai' => $today->subDays(5)->format('Y-m-d'),
        ]);

        $paketSelesaiNoDoc = $this->createPaket($instansi->id, $surabaya->id, [
            'nama' => 'Paket Selesai Tanpa Dokumen',
            'status' => StatusPaket::Selesai,
            'pagu' => 500000000.00,
            'nilai_kontrak' => 450000000.00,
        ]);

        $this->artisan('jejakdana:run-findings')
            ->expectsOutputToContain('[OK]')
            ->assertExitCode(0);

        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paketOverdue->id,
            'jenis' => JenisTemuan::TenggatTerlampaui->value,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paketOverdue->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu->value,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paketSelesaiNoDoc->id,
            'jenis' => JenisTemuan::DokumenTidakTersedia->value,
            'is_active' => true,
        ]);

        $this->assertSame(1, AuditLog::query()->where('aksi', 'run_findings')->count());
        $this->artisan('jejakdana:audit-verify')->assertExitCode(0);

        $mvRow = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '3578')
            ->where('tahun', 2026)
            ->first();
        $this->assertNotNull($mvRow);
        $this->assertSame(2, (int) $mvRow->total_paket);
        $this->assertSame(1, (int) $mvRow->temuan_prioritas);
        $this->assertSame(1, (int) $mvRow->lewat_tenggat_count);

        // Traversal, absolute outside paths, and non-csv extensions must be rejected
        $this->artisan('jejakdana:export-sprint1-check', [
            '--output' => '../../outside_escape.csv',
        ])->assertExitCode(1);
        $this->artisan('jejakdana:export-sprint1-check', [
            '--output' => '/tmp/outside_escape.csv',
        ])->assertExitCode(1);
        $this->artisan('jejakdana:export-sprint1-check', [
            '--output' => 'storage/app/not_a_csv.txt',
        ])->assertExitCode(1);

        $relativeOutput = 'storage/app/testing/sprint1_check_export.csv';
        $absoluteOutput = base_path($relativeOutput);

        try {
            $this->artisan('jejakdana:export-sprint1-check', [
                '--output' => $relativeOutput,
            ])
                ->expectsOutputToContain('[WARN] Below Sprint 1 Gate (2 < 40 packages)')
                ->assertExitCode(0);

            $this->assertFileExists($absoluteOutput);
            $csvLines = array_map(
                static fn (string $line): array => str_getcsv($line, ',', '"', ''),
                file($absoluteOutput, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
            );

            $this->assertCount(3, $csvLines); // header + 2 packages
            $headers = $csvLines[0];
            $this->assertContains('kode_paket', $headers);
            $this->assertContains('active_findings_count', $headers);
            $this->assertContains('active_findings_titles', $headers);

            $namaIdx = array_search('nama', $headers, true);
            $paguIdx = array_search('pagu', $headers, true);
            $jadwalIdx = array_search('jadwal_selesai', $headers, true);
            $countIdx = array_search('active_findings_count', $headers, true);
            $titlesIdx = array_search('active_findings_titles', $headers, true);
            $this->assertIsInt($namaIdx);
            $this->assertIsInt($paguIdx);
            $this->assertIsInt($jadwalIdx);
            $this->assertIsInt($countIdx);
            $this->assertIsInt($titlesIdx);

            // Formula-leading '=' in nama must be neutralized while preserving dates/numbers unmangled
            $this->assertStringStartsWith("'=CMD|", $csvLines[1][$namaIdx]);
            $this->assertSame('1000000000.00', $csvLines[1][$paguIdx]);
            $this->assertSame($today->subDays(5)->format('Y-m-d'), $csvLines[1][$jadwalIdx]);
            $this->assertSame('2', $csvLines[1][$countIdx]);
            $this->assertStringContainsString('Tenggat terlampaui 5 hari', $csvLines[1][$titlesIdx]);
            $this->assertStringContainsString('Nilai kontrak 99,6% dari pagu', $csvLines[1][$titlesIdx]);
            $this->assertSame('1', $csvLines[2][$countIdx]);
            $this->assertSame('Dokumen kontrak dan RAB belum terpublikasi', $csvLines[2][$titlesIdx]);

            // Create 38 more packages (total 40) to verify [PASS] Sprint 1 Gate met
            for ($i = 0; $i < 38; $i++) {
                $this->createPaket($instansi->id, $surabaya->id);
            }

            $this->artisan('jejakdana:export-sprint1-check', [
                '--output' => $relativeOutput,
            ])
                ->expectsOutputToContain('[PASS] Sprint 1 Gate met (40 >= 40 packages)')
                ->assertExitCode(0);
        } finally {
            File::delete($absoluteOutput);
        }
    }

    public function test_partial_custom_rules_engine_does_not_deactivate_other_rule_findings_and_falls_back_empty_version(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = $this->createInstansi($surabaya->id);

        $today = CarbonImmutable::today(config('app.timezone', 'Asia/Jakarta'));
        $paket = $this->createPaket($instansi->id, $surabaya->id, [
            'status' => StatusPaket::Aktif,
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 996000000.00,
            'jadwal_mulai' => $today->subDays(30)->format('Y-m-d'),
            'jadwal_selesai' => $today->subDays(4)->format('Y-m-d'),
        ]);

        // Evaluate with all rules first -> both tenggat_terlampaui and kontrak_mendekati_pagu become active
        app(TemuanEngine::class)->evaluatePaket($paket);

        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui->value,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu->value,
            'is_active' => true,
        ]);

        // Clear overdue condition and evaluate ONLY TenggatTerlampauiRule
        $paket->jadwal_selesai = $today->addDays(10)->format('Y-m-d');
        $paket->save();

        $partialEngine = new TemuanEngine([new TenggatTerlampauiRule]);
        $partialEngine->evaluatePaket($paket->fresh());

        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui->value,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('temuan', [
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu->value,
            'is_active' => true,
        ]);

        // Explicit empty or null findings_version falls back cleanly to 'v1.0'
        $originalVersion = config('jejakdana.findings_version');
        try {
            config(['jejakdana.findings_version' => '']);
            $emptyVerRes = (new TemuanEngine([new TenggatTerlampauiRule]))->evaluateAll();
            $this->assertSame('v1.0', $emptyVerRes['versi_algoritma']);

            config(['jejakdana.findings_version' => null]);
            $nullVerRes = (new TemuanEngine([new TenggatTerlampauiRule]))->evaluateAll();
            $this->assertSame('v1.0', $nullVerRes['versi_algoritma']);
        } finally {
            config(['jejakdana.findings_version' => $originalVersion]);
        }
    }

    private function createInstansi(int $wilayahId, ?string $nama = null): Instansi
    {
        $this->sequence++;
        $resolvedNama = $nama ?? sprintf('Dinas Uji Pengadaan %d', $this->sequence);

        return Instansi::create([
            'nama' => $resolvedNama,
            'nama_normalized' => mb_strtolower($resolvedNama),
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $wilayahId,
        ]);
    }

    private function createPenyedia(string $nama): Penyedia
    {
        return Penyedia::create([
            'nama' => $nama,
            'nama_normalized' => mb_strtolower($nama),
            'npwp_hmac' => hash('sha256', $nama.++$this->sequence),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPaket(int $instansiId, ?int $wilayahId, array $overrides = []): Paket
    {
        $seq = ++$this->sequence;
        $kodePaket = (string) (900000 + $seq);

        return Paket::create(array_merge([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => $kodePaket,
            'tahun' => 2026,
            'nama' => "Paket Pengadaan Uji {$seq}",
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1000000000.00,
            'hps' => 950000000.00,
            'nilai_kontrak' => 800000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiId,
            'wilayah_id' => $wilayahId,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'jadwal_mulai' => '2026-01-10',
            'jadwal_selesai' => '2026-12-31',
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => "https://lpse.surabaya.go.id/eproc4/lelang/{$kodePaket}/pengumumanlelang",
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', "paket-{$kodePaket}"),
        ], $overrides));
    }
}
