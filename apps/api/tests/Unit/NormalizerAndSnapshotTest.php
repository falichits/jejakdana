<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Pipeline\Services\LpseHtmlParser;
use App\Domain\Pipeline\Services\PaketNormalizer;
use App\Domain\Pipeline\Services\PaketPersistenceService;
use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Pipeline\Services\RupiahParser;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\StatusPaket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class NormalizerAndSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_rupiah_parser_handles_indonesian_currency_and_nulls(): void
    {
        $this->assertSame('4950000000.00', RupiahParser::parse('Rp 4.950.000.000,00'));
        $this->assertSame('125000000.50', RupiahParser::parse('125.000.000,50'));
        $this->assertSame('500000.00', RupiahParser::parse('Rp. 500.000'));
        $this->assertSame('500000.00', RupiahParser::parse('Rp 500.000,-'));
        $this->assertSame('4500000000.00', RupiahParser::parse('4500000000'));
        $this->assertSame('4500000000.50', RupiahParser::parse('4500000000.50'));
        $this->assertSame('999999999999999.99', RupiahParser::parse('Rp 999.999.999.999.999,99'));

        $this->assertNull(RupiahParser::parse('-'));
        $this->assertNull(RupiahParser::parse('Rp -'));
        $this->assertNull(RupiahParser::parse(''));
        $this->assertNull(RupiahParser::parse('   '));
        $this->assertNull(RupiahParser::parse('N/A'));
        $this->assertNull(RupiahParser::parse('Tidak ada'));
        $this->assertNull(RupiahParser::parse(null));
    }

    public function test_pii_sanitizer_strips_titles_and_hmacs_npwp(): void
    {
        $sanitizer = app(PiiSanitizer::class);

        $this->assertSame('B.S.', $sanitizer->toInitials('Dr. Ir. H. Budi Santoso, S.T., M.T.'));
        $this->assertSame('A.F.', PiiSanitizer::toInitials('Ir. Ahmad Fauzi, M.M.'));
        $this->assertSame('S.A.', PiiSanitizer::toInitials('Prof. Dr. Hj. Siti Aminah, S.Sos., M.AP.'));
        $this->assertSame('A.W.', PiiSanitizer::toInitials('K.H. Abdurrahman Wahid, S.IP., M.Si.'));
        $this->assertSame('D.L.', PiiSanitizer::toInitials('Dra. Dewi Lestari, A.Md.'));
        $this->assertSame('H.W.', PiiSanitizer::toInitials('Hendra Wijaya'));
        $this->assertNull(PiiSanitizer::toInitials('Dr. Ir.'));
        $this->assertNull(PiiSanitizer::toInitials('-'));
        $this->assertNull(PiiSanitizer::toInitials(''));
        $this->assertNull(PiiSanitizer::toInitials(null));

        $hmac1 = $sanitizer->hmacNpwp('01.234.567.8-901.000');
        $hmac2 = PiiSanitizer::hmacNpwp('012345678901000');

        $this->assertNotNull($hmac1);
        $this->assertSame($hmac1, $hmac2);
        $this->assertSame(64, strlen($hmac1));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hmac1);
        $this->assertStringNotContainsString('01234567', $hmac1);

        $this->assertNull(PiiSanitizer::hmacNpwp('-'));
        $this->assertNull(PiiSanitizer::hmacNpwp(''));
        $this->assertNull(PiiSanitizer::hmacNpwp('12345'));
        $this->assertNull(PiiSanitizer::hmacNpwp(null));
    }

    public function test_lpse_html_parser_extracts_fields_from_archived_spse_html(): void
    {
        $html = File::get(base_path('tests/Fixtures/lpse_surabaya_sample.html'));
        $sourceUrl = 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';

        $parsed = app(LpseHtmlParser::class)->parseDetailHtml($html, $sourceUrl);

        $this->assertSame('10045099', $parsed['kode_paket']);
        $this->assertSame('Rehabilitasi Jalan dan Saluran Drainase Kecamatan Rungkut', $parsed['nama']);
        $this->assertSame('Rp. 4.950.000.000,00', $parsed['pagu']);
        $this->assertSame('Rp. 4.890.000.000,00', $parsed['hps']);
        $this->assertSame('Dinas Sumber Daya Air dan Bina Marga Kota Surabaya', $parsed['satker']);
        $this->assertSame('Kecamatan Rungkut - Surabaya (Kota)', $parsed['lokasi_text']);
        $this->assertSame('APBD', $parsed['sumber_dana']);
        $this->assertSame($sourceUrl, $parsed['sumber_url']);
        $this->assertSame('Dr. Ir. H. Budi Santoso, S.T., M.T.', $parsed['ppk']);
        $this->assertSame(2026, $parsed['tahun']);

        // Malformed / broken HTML must parse gracefully without fatal errors
        $malformed = '<table><tr><th>Kode Tender<td>998877<tr><th>Nama Tender<td>Perbaikan <b>Jalan<tr><th>Nilai Pagu Paket<td>Rp 250.000.000';
        $malformedParsed = app(LpseHtmlParser::class)->parseDetailHtml($malformed, 'https://lpse.surabaya.go.id/eproc4/lelang/998877');
        $this->assertSame('998877', $malformedParsed['kode_paket']);
        $this->assertSame('Perbaikan Jalan', $malformedParsed['nama']);
        $this->assertSame('Rp 250.000.000', $malformedParsed['pagu']);
        $this->assertSame('https://lpse.surabaya.go.id/eproc4/lelang/998877', $malformedParsed['sumber_url']);

        $emptyParsed = app(LpseHtmlParser::class)->parseDetailHtml('', $sourceUrl);
        $this->assertSame($sourceUrl, $emptyParsed['sumber_url']);
    }

    public function test_upsert_is_idempotent_and_records_diff_when_pagu_changes(): void
    {
        $this->seed();
        $normalizer = app(PaketNormalizer::class);
        $persistence = app(PaketPersistenceService::class);

        $raw = [
            'kode_paket' => '10045012',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Jalan Rungkut Industri',
            'jenis' => 'Pekerjaan Konstruksi',
            'metode' => 'Tender',
            'pagu' => 'Rp 4.500.000.000,00',
            'hps' => 'Rp 4.450.000.000,00',
            'nilai_kontrak' => '',
            'status' => 'Aktif',
            'satker' => 'Dinas Sumber Daya Air dan Bina Marga Kota Surabaya',
            'sumber_dana' => 'APBD',
            'ppk' => 'Ir. Ahmad Fauzi, M.M.',
            'lokasi_text' => 'Kecamatan Rungkut, Kota Surabaya',
            'penyedia_nama' => 'PT Karya Jalan Nusantara',
            'penyedia_npwp' => '01.234.567.8-609.000',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10045012/pengumumanlelang',
        ];

        $norm1 = $normalizer->normalize($raw, 'lpse_surabaya');
        $res1 = $persistence->upsertWithSnapshot($norm1, 'lpse_surabaya/2026/12/02/a.html');

        $apbdKabkotaId = (int) SumberDana::query()->where('kode', 'APBD_KABKOTA')->value('id');
        $rungkutId = (int) DB::table('wilayah')->where('kode_bps', '357803')->value('id');

        $this->assertTrue($res1['created']);
        $this->assertTrue($res1['snapshot_created']);
        $this->assertNull($res1['diff']);
        $this->assertInstanceOf(Paket::class, $res1['paket']);
        $this->assertSame('A.F.', $res1['paket']->ppk_inisial);
        $this->assertNull($res1['paket']->nilai_kontrak);
        $this->assertSame($apbdKabkotaId, $res1['paket']->sumber_dana_id);
        $this->assertSame($rungkutId, $res1['paket']->wilayah_id);
        $this->assertSame(PresisiLokasi::Kecamatan, $res1['paket']->presisi_lokasi);
        $this->assertSame(JenisPaket::Konstruksi, $res1['paket']->jenis);
        $this->assertSame(MetodePengadaan::Tender, $res1['paket']->metode);
        $this->assertSame(StatusPaket::Aktif, $res1['paket']->status);
        $this->assertSame(1, Peserta::query()->where('paket_id', $res1['paket']->id)->where('menang', true)->count());
        $this->assertSame(0, Kontrak::query()->where('paket_id', $res1['paket']->id)->count());

        // Ensure raw PII (full PPK name and raw NPWP digits) NEVER leaks into snapshot or penyedia
        $firstSnapshotRawPayload = (string) DB::table('snapshot')->where('paket_id', $res1['paket']->id)->value('payload');
        $this->assertStringNotContainsString('Ahmad Fauzi', $firstSnapshotRawPayload);
        $this->assertStringNotContainsString('01.234.567.8-609.000', $firstSnapshotRawPayload);
        $this->assertStringNotContainsString('012345678609000', $firstSnapshotRawPayload);
        $this->assertSame(
            PiiSanitizer::hmacNpwp('01.234.567.8-609.000'),
            Penyedia::query()->firstOrFail()->npwp_hmac
        );

        $pertamaDilihatInitial = $res1['paket']->pertama_dilihat->toIso8601String();

        // Impor ulang data identik -> tidak boleh tambah paket maupun snapshot
        $res2 = $persistence->upsertWithSnapshot($norm1, 'lpse_surabaya/2026/12/02/a.html');
        $this->assertFalse($res2['created']);
        $this->assertFalse($res2['snapshot_created']);
        $this->assertNull($res2['diff']);
        $this->assertSame(1, DB::table('paket')->count());
        $this->assertSame(1, DB::table('snapshot')->count());
        $this->assertSame($pertamaDilihatInitial, $res2['paket']->pertama_dilihat->toIso8601String());

        // Pagu naik Rp500 juta -> snapshot baru dengan diff.pagu dan changed_fields ['pagu']
        $raw['pagu'] = 'Rp 5.000.000.000,00';
        $norm3 = $normalizer->normalize($raw, 'lpse_surabaya');
        $res3 = $persistence->upsertWithSnapshot($norm3, 'lpse_surabaya/2026/12/03/b.html');

        $this->assertFalse($res3['created']);
        $this->assertTrue($res3['snapshot_created']);
        $this->assertSame('4500000000.00', $res3['diff']['pagu']['old']);
        $this->assertSame('5000000000.00', $res3['diff']['pagu']['new']);
        $this->assertSame(2, DB::table('snapshot')->count());

        $latestSnapshot = Snapshot::query()
            ->where('paket_id', $res3['paket']->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertContains('pagu', $latestSnapshot->changed_fields);
        $rawChangedFields = DB::selectOne('SELECT changed_fields FROM snapshot WHERE id = ?', [$latestSnapshot->id]);
        $this->assertSame('{pagu}', $rawChangedFields->changed_fields);

        // Multi-field update (status & penyedia_nama) -> TEXT[] stores multiple changed_fields cleanly
        $raw['status'] = 'Selesai';
        $raw['penyedia_nama'] = 'PT Konstruksi Surabaya Jaya';
        $raw['penyedia_npwp'] = '02.999.888.7-609.000';
        $norm4 = $normalizer->normalize($raw, 'lpse_surabaya');
        $res4 = $persistence->upsertWithSnapshot($norm4, 'lpse_surabaya/2026/12/04/c.html');

        $this->assertTrue($res4['snapshot_created']);
        $this->assertSame('aktif', $res4['diff']['status']['old']);
        $this->assertSame('selesai', $res4['diff']['status']['new']);
        $this->assertSame('PT Karya Jalan Nusantara', $res4['diff']['penyedia_nama']['old']);
        $this->assertSame('PT Konstruksi Surabaya Jaya', $res4['diff']['penyedia_nama']['new']);

        $fourthSnapshot = Snapshot::query()
            ->where('paket_id', $res4['paket']->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertSame(['status', 'penyedia_nama'], $fourthSnapshot->changed_fields);
        $rawFourthChangedFields = DB::selectOne('SELECT changed_fields FROM snapshot WHERE id = ?', [$fourthSnapshot->id]);
        $this->assertSame('{status,penyedia_nama}', $rawFourthChangedFields->changed_fields);
        $this->assertSame(1, Peserta::query()->where('paket_id', $res4['paket']->id)->where('menang', true)->count());
    }

    public function test_full_html_to_persistence_pipeline_on_fixture(): void
    {
        $this->seed();

        $html = File::get(base_path('tests/Fixtures/lpse_surabaya_sample.html'));
        $sourceUrl = 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';

        $parsed = app(LpseHtmlParser::class)->parseDetailHtml($html, $sourceUrl);
        $normalized = app(PaketNormalizer::class)->normalize($parsed, 'lpse_surabaya');
        $result = app(PaketPersistenceService::class)->upsertWithSnapshot($normalized, 'lpse_surabaya/2026/12/03/fixture.html');

        $this->assertTrue($result['created']);
        $this->assertTrue($result['snapshot_created']);
        $this->assertSame('B.S.', $result['paket']->ppk_inisial);
        $this->assertSame('4950000000.00', $result['paket']->pagu);
        $this->assertSame('4890000000.00', $result['paket']->hps);
        $this->assertNull($result['paket']->nilai_kontrak);
        $this->assertSame(PresisiLokasi::Kecamatan, $result['paket']->presisi_lokasi);
        $this->assertSame('2026-01-20', $result['paket']->jadwal_mulai?->format('Y-m-d'));
        $this->assertSame('2026-07-15', $result['paket']->jadwal_selesai?->format('Y-m-d'));
    }

    public function test_wilayah_resolution_fallbacks_and_kontrak_upsert_idempotency(): void
    {
        $this->seed();
        $normalizer = app(PaketNormalizer::class);
        $persistence = app(PaketPersistenceService::class);

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');

        $kabkotaNorm = $normalizer->normalize([
            'kode_paket' => '10045055',
            'tahun' => 2026,
            'nama' => 'Pengadaan Kendaraan Operasional',
            'jenis' => 'Pengadaan Barang',
            'metode' => 'E-Purchasing',
            'pagu' => 'Rp 900.000.000,00',
            'hps' => 'Rp 880.000.000,00',
            'nilai_kontrak' => 'Rp 850.000.000,00',
            'status' => 'Tender Sudah Selesai',
            'satker' => 'Dinas Perhubungan Kota Surabaya',
            'sumber_dana' => 'APBN',
            'ppk' => 'Siti Nurhaliza, S.E.',
            'lokasi_text' => 'Kota Surabaya',
            'penyedia_nama' => 'PT Maju Bersama',
            'penyedia_npwp' => '02.345.678.9-601.000',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10045055',
        ], 'lpse_surabaya');

        $res = $persistence->upsertWithSnapshot($kabkotaNorm, 'lpse_surabaya/2026/12/03/k1.html');
        $this->assertSame($surabayaId, $res['paket']->wilayah_id);
        $this->assertSame(PresisiLokasi::Kabkota, $res['paket']->presisi_lokasi);
        $this->assertSame('850000000.00', $res['paket']->nilai_kontrak);
        $this->assertSame(StatusPaket::Selesai, $res['paket']->status);
        $this->assertSame(MetodePengadaan::EPurchasing, $res['paket']->metode);
        $this->assertSame(1, Kontrak::query()->where('paket_id', $res['paket']->id)->count());

        // Re-importing does not duplicate kontrak
        $persistence->upsertWithSnapshot($kabkotaNorm, 'lpse_surabaya/2026/12/03/k1.html');
        $this->assertSame(1, Kontrak::query()->where('paket_id', $res['paket']->id)->count());

        // Unknown location resolves to tidak_diketahui
        $unknownNorm = $normalizer->normalize([
            'kode_paket' => '10045056',
            'tahun' => 2026,
            'nama' => 'Pengadaan Jasa Konsultansi',
            'jenis' => 'Jasa Konsultansi',
            'metode' => 'Seleksi',
            'pagu' => 'Rp 300.000.000,00',
            'status' => 'Draft',
            'satker' => 'Bagian Umum',
            'lokasi_text' => 'Alamat Tidak Tercantum',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10045056',
        ], 'lpse_surabaya');

        $this->assertNull($unknownNorm['wilayah_id']);
        $this->assertSame(PresisiLokasi::TidakDiketahui->value, $unknownNorm['presisi_lokasi']);
    }
}
