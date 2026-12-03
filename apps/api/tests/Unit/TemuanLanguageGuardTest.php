<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Temuan\Services\TemuanEngine;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TemuanLanguageGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Accusatory words strictly prohibited anywhere in rule titles or detail payloads.
     *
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

    public function test_all_five_sprint1_rules_emit_strictly_neutral_indonesian_titles_and_details(): void
    {
        $this->seed();
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();

        $instansi = Instansi::create([
            'nama' => 'Dinas Pekerjaan Umum Surabaya',
            'nama_normalized' => 'dinas pekerjaan umum surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $penyedia = Penyedia::create([
            'nama' => 'PT Konstruksi Nusantara',
            'nama_normalized' => 'pt konstruksi nusantara',
            'npwp_hmac' => hash('sha256', 'language-guard-penyedia'),
        ]);

        $today = CarbonImmutable::today(config('app.timezone', 'Asia/Jakarta'));

        // Prior 2 wins in same wilayah within 3 years + non-tender instansi majority
        $win2024 = $this->createPaket($instansi->id, $surabaya->id, 1, [
            'tahun' => 2024,
            'metode' => MetodePengadaan::Tender,
            'status' => StatusPaket::Selesai,
        ]);
        $win2025 = $this->createPaket($instansi->id, $surabaya->id, 2, [
            'tahun' => 2025,
            'metode' => MetodePengadaan::Tender,
            'status' => StatusPaket::Selesai,
        ]);

        foreach ([$win2024, $win2025] as $won) {
            Peserta::create([
                'paket_id' => $won->id,
                'penyedia_id' => $penyedia->id,
                'menang' => true,
            ]);
        }

        // Package A (aktif): triggers tenggat_terlampaui, kontrak_mendekati_pagu, penyedia_berulang, penunjukan_langsung_tinggi
        $paketA = $this->createPaket($instansi->id, $surabaya->id, 3, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::PenunjukanLangsung,
            'status' => StatusPaket::Aktif,
            'pagu' => 1000000000.00,
            'nilai_kontrak' => 998000000.00,
            'jadwal_mulai' => $today->subDays(40)->format('Y-m-d'),
            'jadwal_selesai' => $today->subDays(4)->format('Y-m-d'),
        ]);
        Peserta::create([
            'paket_id' => $paketA->id,
            'penyedia_id' => $penyedia->id,
            'menang' => true,
        ]);
        Kontrak::create([
            'paket_id' => $paketA->id,
            'penyedia_id' => $penyedia->id,
            'nilai' => 998000000.00,
            'provenance_label' => ProvenanceLabel::Portal,
        ]);

        // Two more 2026 packages for instansi so non-tender proportion = 2/3 = 66.7%
        $paketB = $this->createPaket($instansi->id, $surabaya->id, 4, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::PengadaanLangsung,
            'status' => StatusPaket::Selesai,
            'pagu' => 500000000.00,
            'nilai_kontrak' => 400000000.00,
        ]);
        $this->createPaket($instansi->id, $surabaya->id, 5, [
            'tahun' => 2026,
            'metode' => MetodePengadaan::Tender,
            'status' => StatusPaket::Aktif,
        ]);

        $engine = app(TemuanEngine::class);
        $engine->evaluatePaket($paketA);
        $engine->evaluatePaket($paketB);

        $allTemuan = Temuan::query()->where('is_active', true)->get();
        $emittedJenis = $allTemuan
            ->map(static fn (Temuan $temuan): string => $temuan->jenis->value)
            ->unique()
            ->values()
            ->all();

        $expectedAllFive = [
            JenisTemuan::TenggatTerlampaui->value,
            JenisTemuan::KontrakMendekatiPagu->value,
            JenisTemuan::PenyediaBerulang->value,
            JenisTemuan::PenunjukanLangsungTinggi->value,
            JenisTemuan::DokumenTidakTersedia->value,
        ];

        foreach ($expectedAllFive as $expectedJenis) {
            $this->assertContains($expectedJenis, $emittedJenis, "Expected rule {$expectedJenis} to be triggered");
        }

        foreach ($allTemuan as $temuan) {
            $this->assertNotSame('', trim($temuan->judul_netral));
            $this->assertIsArray($temuan->detail);
            $this->assertNotEmpty($temuan->detail);

            $serialized = mb_strtolower($temuan->judul_netral.' '.json_encode($temuan->detail, JSON_THROW_ON_ERROR));

            foreach (self::BANNED_WORDS as $banned) {
                $this->assertStringNotContainsString(
                    $banned,
                    $serialized,
                    "Temuan [{$temuan->jenis->value}] contains banned accusatory term '{$banned}': {$serialized}"
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPaket(int $instansiId, int $wilayahId, int $seq, array $overrides = []): Paket
    {
        $kode = '8800'.$seq;

        return Paket::create(array_merge([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => $kode,
            'tahun' => 2026,
            'nama' => "Paket Guard Uji {$seq}",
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
            'sumber_url' => "https://lpse.surabaya.go.id/eproc4/lelang/{$kode}/pengumumanlelang",
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => hash('sha256', "guard-{$kode}"),
        ], $overrides));
    }
}
