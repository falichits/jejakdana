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
use Database\Seeders\TestFixtureSeeder;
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
        $this->assertSame('B.S.', PiiSanitizer::toInitials('Dr.Budi Santoso'));
        $this->assertSame('A.F.', PiiSanitizer::toInitials('Ir.Ahmad Fauzi'));
        $this->assertSame('S.A.', PiiSanitizer::toInitials('Prof.Dr.Hj.Siti Aminah, S.T.'));
        $this->assertSame('I.S.', PiiSanitizer::toInitials('Irma Suryani'));
        $this->assertSame('D.K.', PiiSanitizer::toInitials('Drajat Kusuma'));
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
        $this->seed(TestFixtureSeeder::class);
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
        $this->seed(TestFixtureSeeder::class);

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
        $this->seed(TestFixtureSeeder::class);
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

    public function test_lpse_html_parser_ignores_multi_column_th_header_rows(): void
    {
        $html = <<<'HTML'
        <table>
            <tr><th>Kode Tender</th><td>554433</td></tr>
            <tr><th>Nama Tender</th><td>Peningkatan Jalan Lingkar</td></tr>
            <tr><th>Pemenang</th><th>NPWP</th></tr>
            <tr><td>PT Karya</td><td>01.234.567.8-901.000</td></tr>
        </table>
        HTML;

        $parsed = app(LpseHtmlParser::class)->parseDetailHtml(
            $html,
            'https://lpse.surabaya.go.id/eproc4/lelang/554433/pengumumanlelang'
        );

        $this->assertSame('554433', $parsed['kode_paket']);
        $this->assertSame('Peningkatan Jalan Lingkar', $parsed['nama']);
        $this->assertNull($parsed['penyedia_nama']);
    }

    public function test_normalizer_resolves_add_before_dana_desa_avoids_tidak_dak_false_match_and_validates_dates(): void
    {
        $this->seed(TestFixtureSeeder::class);
        $normalizer = app(PaketNormalizer::class);

        $addId = (int) SumberDana::query()->where('kode', 'ADD')->value('id');
        $danaDesaId = (int) SumberDana::query()->where('kode', 'DANA_DESA')->value('id');
        $dakFisikId = (int) SumberDana::query()->where('kode', 'DAK_FISIK')->value('id');

        $base = [
            'kode_paket' => '10099001',
            'tahun' => 2026,
            'nama' => 'Pembangunan Saluran Desa',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10099001',
        ];

        $addNorm = $normalizer->normalize(array_merge($base, ['sumber_dana' => 'Alokasi Dana Desa']), 'lpse_surabaya');
        $this->assertSame($addId, $addNorm['sumber_dana_id']);
        $this->assertSame('ADD', $addNorm['sumber_dana_kode']);

        $ddNorm = $normalizer->normalize(array_merge($base, ['sumber_dana' => 'Dana Desa']), 'lpse_surabaya');
        $this->assertSame($danaDesaId, $ddNorm['sumber_dana_id']);

        $tidakDiketahuiNorm = $normalizer->normalize(array_merge($base, ['sumber_dana' => 'Tidak diketahui']), 'lpse_surabaya');
        $this->assertNull($tidakDiketahuiNorm['sumber_dana_id']);
        $this->assertNull($tidakDiketahuiNorm['sumber_dana_kode']);

        $tidakTercantumNorm = $normalizer->normalize(array_merge($base, ['sumber_dana' => 'Tidak tercantum']), 'lpse_surabaya');
        $this->assertNull($tidakTercantumNorm['sumber_dana_id']);

        $dakNorm = $normalizer->normalize(array_merge($base, ['sumber_dana' => 'DAK']), 'lpse_surabaya');
        $this->assertSame($dakFisikId, $dakNorm['sumber_dana_id']);

        $invalidDatesNorm = $normalizer->normalize(array_merge($base, [
            'jadwal_mulai' => '31 Februari 2026',
            'jadwal_selesai' => '2026-13-45',
        ]), 'lpse_surabaya');
        $this->assertNull($invalidDatesNorm['jadwal_mulai']);
        $this->assertNull($invalidDatesNorm['jadwal_selesai']);

        $invalidSlashDateNorm = $normalizer->normalize(array_merge($base, [
            'jadwal_mulai' => '31/02/2026',
            'jadwal_selesai' => '20/01/2026',
        ]), 'lpse_surabaya');
        $this->assertNull($invalidSlashDateNorm['jadwal_mulai']);
        $this->assertSame('2026-01-20', $invalidSlashDateNorm['jadwal_selesai']);
    }

    public function test_persistence_clears_winner_on_null_handles_npwp_race_and_strips_raw_pii_from_payload_fallback(): void
    {
        $this->seed(TestFixtureSeeder::class);
        $normalizer = app(PaketNormalizer::class);
        $persistence = app(PaketPersistenceService::class);

        $raw = [
            'kode_paket' => '10099002',
            'tahun' => 2026,
            'nama' => 'Pekerjaan Drainase Wonokromo',
            'jenis' => 'Pekerjaan Konstruksi',
            'metode' => 'Tender',
            'pagu' => 'Rp 2.000.000.000,00',
            'status' => 'Aktif',
            'satker' => 'Dinas Sumber Daya Air dan Bina Marga Kota Surabaya',
            'ppk' => 'Ir. Ahmad Fauzi, M.M.',
            'penyedia_nama' => 'PT Karya Awal',
            'penyedia_npwp' => '01.111.222.3-444.000',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10099002',
        ];

        $res1 = $persistence->upsertWithSnapshot($normalizer->normalize($raw, 'lpse_surabaya'), 'lpse_surabaya/2026/12/03/w1.html');
        $paketId = $res1['paket']->id;
        $this->assertSame(1, Peserta::query()->where('paket_id', $paketId)->where('menang', true)->count());

        // Winner becomes null -> diff records transition AND menang is reset to false
        $raw['penyedia_nama'] = null;
        $raw['penyedia_npwp'] = null;
        $res2 = $persistence->upsertWithSnapshot($normalizer->normalize($raw, 'lpse_surabaya'), 'lpse_surabaya/2026/12/03/w2.html');

        $this->assertTrue($res2['snapshot_created']);
        $this->assertSame(['old' => 'PT Karya Awal', 'new' => null], $res2['diff']['penyedia_nama']);
        $this->assertSame(0, Peserta::query()->where('paket_id', $paketId)->where('menang', true)->count());
        $this->assertSame(1, Peserta::query()->where('paket_id', $paketId)->where('menang', false)->count());

        // Subsequent update with penyedia_nama still null must NOT falsely diff against stale peserta
        $raw['pagu'] = 'Rp 2.200.000.000,00';
        $res3 = $persistence->upsertWithSnapshot($normalizer->normalize($raw, 'lpse_surabaya'), 'lpse_surabaya/2026/12/03/w3.html');
        $this->assertTrue($res3['snapshot_created']);
        $this->assertArrayHasKey('pagu', $res3['diff']);
        $this->assertArrayNotHasKey('penyedia_nama', $res3['diff']);

        // Simulate concurrent npwp_hmac unique constraint race during Penyedia insert
        $raceNpwp = '09.888.777.6-555.000';
        $raceHmac = PiiSanitizer::hmacNpwp($raceNpwp);
        $raceTriggered = false;

        DB::beforeExecuting(function (string $query) use ($raceHmac, &$raceTriggered): void {
            if (! $raceTriggered && str_contains($query, 'ON CONFLICT (npwp_hmac) DO NOTHING')) {
                $raceTriggered = true;
                DB::table('penyedia')->insert([
                    'nama' => 'PT Pesaing Serentak',
                    'nama_normalized' => 'pt pesaing serentak',
                    'npwp_hmac' => $raceHmac,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $raceNorm = $normalizer->normalize([
            'kode_paket' => '10099003',
            'tahun' => 2026,
            'nama' => 'Paket Uji Race NPWP',
            'penyedia_nama' => 'PT Pesaing Serentak',
            'penyedia_npwp' => $raceNpwp,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10099003',
        ], 'lpse_surabaya');

        $raceRes = $persistence->upsertWithSnapshot($raceNorm, 'lpse_surabaya/2026/12/03/race.html');
        $this->assertTrue($raceTriggered);
        $this->assertTrue($raceRes['created']);
        $this->assertSame(1, Penyedia::query()->where('npwp_hmac', $raceHmac)->count());

        // Direct caller omitting 'payload' key must still have raw PII keys stripped from snapshot.payload
        $manualNorm = $normalizer->normalize([
            'kode_paket' => '10099004',
            'tahun' => 2026,
            'nama' => 'Paket Uji Strip Payload Fallback',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10099004',
        ], 'lpse_surabaya');
        unset($manualNorm['payload']);
        $manualNorm['ppk'] = 'Dr. Rahasia Penuh, S.T.';
        $manualNorm['ppk_nama'] = 'Rahasia Nama PPK';
        $manualNorm['penyedia_npwp'] = '08.765.432.1-609.000';
        $manualNorm['npwp'] = '087654321609000';

        $manualRes = $persistence->upsertWithSnapshot($manualNorm, 'lpse_surabaya/2026/12/03/manual.html');
        $rawStoredPayload = (string) DB::table('snapshot')->where('paket_id', $manualRes['paket']->id)->value('payload');
        $decodedStoredPayload = json_decode($rawStoredPayload, true);

        $this->assertArrayNotHasKey('ppk', $decodedStoredPayload);
        $this->assertArrayNotHasKey('ppk_nama', $decodedStoredPayload);
        $this->assertArrayNotHasKey('penyedia_npwp', $decodedStoredPayload);
        $this->assertArrayNotHasKey('npwp', $decodedStoredPayload);
        $this->assertStringNotContainsString('Rahasia Penuh', $rawStoredPayload);
        $this->assertStringNotContainsString('087654321609000', $rawStoredPayload);
    }

    public function test_hmac_npwp_fails_closed_when_pepper_is_missing_or_default_in_production(): void
    {
        $originalPepper = config('jejakdana.npwp_pepper');

        try {
            config(['jejakdana.npwp_pepper' => '']);
            $caughtEmpty = false;
            try {
                PiiSanitizer::hmacNpwp('01.234.567.8-901.000');
            } catch (\RuntimeException $e) {
                $caughtEmpty = true;
                $this->assertStringContainsString('APP_NPWP_PEPPER', $e->getMessage());
            }
            $this->assertTrue($caughtEmpty, 'Expected RuntimeException when npwp_pepper is empty.');

            config(['jejakdana.npwp_pepper' => null]);
            $caughtNull = false;
            try {
                PiiSanitizer::hmacNpwp('01.234.567.8-901.000');
            } catch (\RuntimeException $e) {
                $caughtNull = true;
                $this->assertStringContainsString('APP_NPWP_PEPPER', $e->getMessage());
            }
            $this->assertTrue($caughtNull, 'Expected RuntimeException when npwp_pepper is null.');

            config(['jejakdana.npwp_pepper' => 'dev-pepper-change-in-prod']);
            $this->app->detectEnvironment(static fn (): string => 'production');
            $caughtProdDefault = false;
            try {
                PiiSanitizer::hmacNpwp('01.234.567.8-901.000');
            } catch (\RuntimeException $e) {
                $caughtProdDefault = true;
                $this->assertStringContainsString('APP_NPWP_PEPPER', $e->getMessage());
            }
            $this->assertTrue($caughtProdDefault, 'Expected RuntimeException when default dev pepper is used outside local/testing.');
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
            config(['jejakdana.npwp_pepper' => $originalPepper]);
        }
    }

    public function test_lpse_html_parser_separates_bid_price_from_contract_value_and_preserves_br_spacing(): void
    {
        $html = <<<'HTML'
        <table>
            <tr><th>Kode Tender</th><td>778899</td></tr>
            <tr><th>Nama Tender</th><td>Pembangunan Trotoar</td></tr>
            <tr><th>Lokasi Pekerjaan</th><td>Kecamatan Rungkut<br>Surabaya</td></tr>
            <tr><th>Nilai Penawaran Terkoreksi</th><td>Rp 950.000.000,00</td></tr>
        </table>
        HTML;

        $parsed = app(LpseHtmlParser::class)->parseDetailHtml(
            $html,
            'https://lpse.surabaya.go.id/eproc4/lelang/778899/pengumumanlelang'
        );

        $this->assertSame('Kecamatan Rungkut Surabaya', $parsed['lokasi_text']);
        $this->assertSame('Rp 950.000.000,00', $parsed['harga_terkoreksi']);
        $this->assertNull($parsed['nilai_kontrak']);

        $withContractHtml = <<<'HTML'
        <table>
            <tr><th>Kode Tender</th><td>778900</td></tr>
            <tr><th>Nama Tender</th><td>Pembangunan Drainase</td></tr>
            <tr><th>Nilai Penawaran Terkoreksi</th><td>Rp 950.000.000,00</td></tr>
            <tr><th>Nilai Kontrak</th><td>Rp 940.000.000,00</td></tr>
        </table>
        HTML;

        $parsedWithContract = app(LpseHtmlParser::class)->parseDetailHtml(
            $withContractHtml,
            'https://lpse.surabaya.go.id/eproc4/lelang/778900/pengumumanlelang'
        );

        $this->assertSame('Rp 950.000.000,00', $parsedWithContract['harga_terkoreksi']);
        $this->assertSame('Rp 940.000.000,00', $parsedWithContract['nilai_kontrak']);
    }

    public function test_normalizer_truncates_oversized_varchar_fields_safely_before_persistence(): void
    {
        $this->seed(TestFixtureSeeder::class);
        $normalizer = app(PaketNormalizer::class);
        $persistence = app(PaketPersistenceService::class);

        $longLpseKode = str_repeat('a', 35);
        $longKodePaket = str_repeat('9', 60);
        $longSatker = str_repeat('S', 300);
        $longPenyedia = str_repeat('P', 300);

        $normalized = $normalizer->normalize([
            'kode_paket' => $longKodePaket,
            'tahun' => 2026,
            'nama' => 'Paket Uji Batas Panjang Kolom',
            'satker' => $longSatker,
            'penyedia_nama' => $longPenyedia,
            'penyedia_npwp' => '01.234.567.8-609.000',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/999',
        ], $longLpseKode);

        $this->assertSame(20, mb_strlen($normalized['lpse_kode'], 'UTF-8'));
        $this->assertSame(40, mb_strlen($normalized['kode_paket'], 'UTF-8'));
        $this->assertSame(255, mb_strlen((string) $normalized['satker'], 'UTF-8'));
        $this->assertSame(255, mb_strlen($normalized['instansi_nama'], 'UTF-8'));
        $this->assertSame(255, mb_strlen($normalized['instansi_nama_normalized'], 'UTF-8'));
        $this->assertSame(255, mb_strlen((string) $normalized['penyedia_nama'], 'UTF-8'));
        $this->assertSame(255, mb_strlen((string) $normalized['penyedia_nama_normalized'], 'UTF-8'));

        $res = $persistence->upsertWithSnapshot($normalized, 'lpse_surabaya/2026/12/03/bounded.html');
        $this->assertTrue($res['created']);
        $this->assertSame(20, mb_strlen($res['paket']->lpse_kode, 'UTF-8'));
        $this->assertSame(40, mb_strlen($res['paket']->kode_paket, 'UTF-8'));
    }
}
