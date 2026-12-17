<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\JadwalTahap;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Pembayaran;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Curated multi-level demonstration dataset spanning all 7 layers of Indonesian public funds:
 * 1. APBN Pusat (MBG, IKN, Jalan Nasional) -> 2. Transfer ke Daerah (DAU, DAK, Dana Desa)
 * -> 3. APBD Provinsi -> 4. APBD Kab/Kota (Surabaya, Pasuruan/PIER, Sidoarjo, Malang)
 * -> 5. Kecamatan/Kelurahan -> 6. Desa (APBDes linked via transfer_id) -> 7. RT/RW & Penerima Manfaat.
 *
 * Kept separate from DatabaseSeeder and TestFixtureSeeder so automated tests remain isolated.
 */
class CompetitionDemoSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        // Ensure BUMN funding source exists for public enterprise tenders (e.g., PT SIER / Kawasan PIER)
        DB::table('sumber_dana')->upsert([
            ['kode' => 'BUMN', 'nama' => 'Anggaran BUMN / Korporasi Publik', 'tipe' => 'lain'],
        ], ['kode'], ['nama', 'tipe']);

        $sumber = DB::table('sumber_dana')->pluck('id', 'kode')->all();

        // Ensure key administrative regions have accurate centroids for map pins & flyTo
        $centroids = [
            '00' => [117.0, -2.2],
            '31' => [106.8456, -6.2088],
            '32' => [107.6191, -6.9175],
            '35' => [112.7521, -7.5361],
            '64' => [116.7094, -0.9619],
            '3578' => [112.7521, -7.2575],
            '3514' => [112.8336, -7.6453], // Kabupaten Pasuruan (Kawasan PIER)
            '3515' => [112.7183, -7.4478], // Kabupaten Sidoarjo
            '3573' => [112.6326, -7.9666], // Kota Malang
            '357803' => [112.7905, -7.3210], // Kec. Rungkut
            '357805' => [112.7422, -7.2695], // Kec. Tegalsari
            '357808' => [112.7592, -7.2746], // Kec. Gubeng
            '357809' => [112.7944, -7.2892], // Kec. Sukolilo
        ];

        foreach ($centroids as $kode => [$lng, $lat]) {
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE kode_bps = ? AND centroid IS NULL',
                [$lng, $lat, $kode],
            );
        }

        $w = $this->resolveWilayah([
            '00', '31', '32', '35', '64',
            '3578', '3514', '3515', '3573',
            '357803', '357805', '357808', '357809',
        ]);

        // Pick one real desa in Kabupaten Pasuruan / Sidoarjo if available, or fall back to 3515
        $desaWilayah = Wilayah::query()
            ->where('tipe', 'desa')
            ->where('kode_bps', 'like', '3515%')
            ->orderBy('kode_bps')
            ->first()
            ?? Wilayah::query()->where('tipe', 'desa')->orderBy('kode_bps')->first();

        if ($desaWilayah !== null) {
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ? AND centroid IS NULL',
                [112.6850, -7.4620, $desaWilayah->id],
            );
        }

        // ==================== INSTANSI ====================
        $instansi = [
            'kemenkeu' => $this->upsertInstansi('Kementerian Keuangan RI (DJPK)', 'kementerian', $w['00']->id, 'kemenkeu.go.id'),
            'bgn' => $this->upsertInstansi('Badan Gizi Nasional', 'lembaga', $w['00']->id, 'bgn.go.id'),
            'oikn' => $this->upsertInstansi('Otorita Ibu Kota Nusantara', 'lembaga', $w['64']->id, 'ikn.go.id'),
            'pupr' => $this->upsertInstansi('Kementerian Pekerjaan Umum (Bina Marga)', 'kementerian', $w['00']->id, 'pu.go.id'),
            'pu_jatim' => $this->upsertInstansi('Dinas Pekerjaan Umum Bina Marga Provinsi Jawa Timur', 'opd_provinsi', $w['35']->id, 'jatimprov.go.id'),
            'dindik_jatim' => $this->upsertInstansi('Dinas Pendidikan Provinsi Jawa Timur', 'opd_provinsi', $w['35']->id, 'jatimprov.go.id'),
            'dishub_dki' => $this->upsertInstansi('Dinas Perhubungan Provinsi DKI Jakarta', 'opd_provinsi', $w['31']->id, 'jakarta.go.id'),
            'pu_jabar' => $this->upsertInstansi('Dinas Bina Marga dan Penataan Ruang Provinsi Jawa Barat', 'opd_provinsi', $w['32']->id, 'jabarprov.go.id'),
            'dsdabm_sby' => $this->upsertInstansi('Dinas Sumber Daya Air dan Bina Marga Kota Surabaya', 'opd_kabkota', $w['3578']->id, 'surabaya.go.id'),
            'dinkes_sby' => $this->upsertInstansi('Dinas Kesehatan Kota Surabaya', 'opd_kabkota', $w['3578']->id, 'surabaya.go.id'),
            'sier' => $this->upsertInstansi('PT Surabaya Industrial Estate Rungkut (SIER)', 'bumn', $w['3514']->id, 'sier.id'),
            'pu_sda' => $this->upsertInstansi('Dinas Pekerjaan Umum Bina Marga dan SDA Kab. Sidoarjo', 'opd_kabkota', $w['3515']->id, 'sidoarjokab.go.id'),
            'pu_mlg' => $this->upsertInstansi('Dinas Pekerjaan Umum Penataan Ruang Kota Malang', 'opd_kabkota', $w['3573']->id, 'malangkota.go.id'),
            'kec_rungkut' => $this->upsertInstansi('Kecamatan Rungkut Kota Surabaya', 'kecamatan', $w['357803']->id, 'surabaya.go.id'),
            'kec_tegalsari' => $this->upsertInstansi('Kecamatan Tegalsari Kota Surabaya', 'kecamatan', $w['357805']->id, 'surabaya.go.id'),
            'kec_sukolilo' => $this->upsertInstansi('Kecamatan Sukolilo Kota Surabaya', 'kecamatan', $w['357809']->id, 'surabaya.go.id'),
            'pemdes' => $this->upsertInstansi('Pemerintah Desa '.$this->safeName($desaWilayah?->nama ?? 'Sukodono'), 'pemdes', ($desaWilayah ?? $w['3515'])->id, null),
        ];

        // ==================== LAPIS 1 & 2: APBN PUSAT & TRANSFER KE DAERAH ====================
        $progMbg = $this->upsertProgram($instansi['bgn']->id, $w['00']->id, 2026, 'APBN-MBG-2026', 'Program Makan Bergizi Gratis (MBG) Nasional (APBN 2026)', 335000000000000.00, null, (int) $sumber['APBN'], LevelPembelanjaan::Pusat, false, null, 'https://anggaran.kemenkeu.go.id');
        $progIkn = $this->upsertProgram($instansi['oikn']->id, $w['00']->id, 2026, 'APBN-IKN-2026', 'Pembangunan Infrastruktur Inti Kawasan IKN', 18500000000000.00, 9200000000000.00, (int) $sumber['APBN'], LevelPembelanjaan::Pusat, false, null, 'https://ikn.go.id/transparansi/apbn-2026');
        $progJalanNas = $this->upsertProgram($instansi['pupr']->id, $w['00']->id, 2026, 'APBN-BM-2026', 'Preservasi & Peningkatan Jalan Nasional Trans-Jawa', 14200000000000.00, 7850000000000.00, (int) $sumber['APBN'], LevelPembelanjaan::Pusat, false, null, 'https://binamarga.pu.go.id/anggaran/2026');

        // Transfer ke Daerah (is_transfer = TRUE -> dipisahkan dari total belanja akhir)
        $trfJatim = $this->upsertProgram($instansi['kemenkeu']->id, $w['00']->id, 2026, 'TKD-DAU-35-2026', 'Transfer ke Daerah — DAU & DAK Provinsi Jawa Timur', 24600000000000.00, 14100000000000.00, (int) $sumber['DAU'], LevelPembelanjaan::Pusat, true, null, 'https://djpk.kemenkeu.go.id/tkd/2026/jatim');
        $trfDakSby = $this->upsertProgram($instansi['kemenkeu']->id, $w['35']->id, 2026, 'TKD-DAK-3578-2026', 'Transfer DAK Fisik Infrastruktur Jalan ke Kota Surabaya', 680000000000.00, 410000000000.00, (int) $sumber['DAK_FISIK'], LevelPembelanjaan::Pusat, true, null, 'https://djpk.kemenkeu.go.id/tkd/2026/surabaya');
        $trfDanaDesa = $this->upsertProgram($instansi['kemenkeu']->id, ($desaWilayah ?? $w['3515'])->id, 2026, 'TKD-DD-2026', 'Transfer Dana Desa APBN Tahun 2026', 1150000000.00, 1150000000.00, (int) $sumber['DANA_DESA'], LevelPembelanjaan::Pusat, true, null, 'https://djpk.kemenkeu.go.id/dana-desa/2026');

        // ==================== LAPIS 3: APBD PROVINSI ====================
        $progJatimJalan = $this->upsertProgram($instansi['pu_jatim']->id, $w['35']->id, 2026, 'APBD-35-BM-01', 'Penyelenggaraan Jalan & Jembatan Provinsi Jawa Timur', 1680000000000.00, 945000000000.00, (int) $sumber['APBD_PROV'], LevelPembelanjaan::Provinsi, false, null, 'https://bpkad.jatimprov.go.id/apbd-2026/bina-marga');
        $progJatimPend = $this->upsertProgram($instansi['dindik_jatim']->id, $w['35']->id, 2026, 'APBD-35-DIK-02', 'Operasional & Bantuan Pendidikan SMA/SMK Jawa Timur', 3450000000000.00, 2120000000000.00, (int) $sumber['APBD_PROV'], LevelPembelanjaan::Provinsi, false, null, 'https://bpkad.jatimprov.go.id/apbd-2026/pendidikan');
        $progDkiTrans = $this->upsertProgram($instansi['dishub_dki']->id, $w['31']->id, 2026, 'APBD-31-HUB-01', 'Pengembangan Transportasi Publik & Halte Terintegrasi DKI Jakarta', 2950000000000.00, 1640000000000.00, (int) $sumber['APBD_PROV'], LevelPembelanjaan::Provinsi, false, null, 'https://apbd.jakarta.go.id/2026/dishub');
        $progJabarJalan = $this->upsertProgram($instansi['pu_jabar']->id, $w['32']->id, 2026, 'APBD-32-BM-01', 'Peningkatan Jalan Strategis Provinsi Jawa Barat', 1420000000000.00, 810000000000.00, (int) $sumber['APBD_PROV'], LevelPembelanjaan::Provinsi, false, null, 'https://opendata.jabarprov.go.id/apbd-2026');
        $progKaltimIkn = $this->upsertProgram($instansi['oikn']->id, $w['64']->id, 2026, 'APBN-64-IKN-01', 'Jaringan Air Bersih & Jalan Akses KIPP Kalimantan Timur', 3100000000000.00, 1520000000000.00, (int) $sumber['APBN'], LevelPembelanjaan::Pusat, false, null, 'https://ikn.go.id/proyek/2026/kipp');

        // ==================== LAPIS 4: APBD KABUPATEN / KOTA ====================
        $progSbyJalan = $this->upsertProgram($instansi['dsdabm_sby']->id, $w['3578']->id, 2026, 'APBD-3578-BM-01', 'Rehabilitasi Jalan, Drainase & Pengendalian Banjir Kota Surabaya', 890000000000.00, 512000000000.00, (int) $sumber['APBD_KABKOTA'], LevelPembelanjaan::Kabkota, false, null, 'https://surabaya.go.id/apbd/2026/dsdabm');
        $progSbyKes = $this->upsertProgram($instansi['dinkes_sby']->id, $w['3578']->id, 2026, 'APBD-3578-KES-02', 'Layanan Kesehatan Masyarakat & Operasional Puskesmas Surabaya', 640000000000.00, 418000000000.00, (int) $sumber['APBD_KABKOTA'], LevelPembelanjaan::Kabkota, false, null, 'https://surabaya.go.id/apbd/2026/dinkes');
        $progPasuruan = $this->upsertProgram($instansi['sier']->id, $w['3514']->id, 2026, 'BUMN-3514-PIER-01', 'Pengembangan Infrastruktur Kawasan Industri PIER Pasuruan', 125000000000.00, 64000000000.00, (int) $sumber['BUMN'], LevelPembelanjaan::Kabkota, false, null, 'https://sier.id/pengadaan/2026/pier');
        $progSda = $this->upsertProgram($instansi['pu_sda']->id, $w['3515']->id, 2026, 'APBD-3515-BM-01', 'Peningkatan Jalan & Jembatan Kabupaten Sidoarjo', 410000000000.00, 235000000000.00, (int) $sumber['APBD_KABKOTA'], LevelPembelanjaan::Kabkota, false, null, 'https://sidoarjokab.go.id/apbd/2026/pu');
        $progMlg = $this->upsertProgram($instansi['pu_mlg']->id, $w['3573']->id, 2026, 'APBD-3573-PU-01', 'Penataan Drainase & Jalan Kota Malang', 275000000000.00, 152000000000.00, (int) $sumber['APBD_KABKOTA'], LevelPembelanjaan::Kabkota, false, null, 'https://malangkota.go.id/apbd/2026/pupr');

        // ==================== LAPIS 5: KECAMATAN / KELURAHAN ====================
        $progRungkut = $this->upsertProgram($instansi['kec_rungkut']->id, $w['357803']->id, 2026, 'ADK-357803-2026', 'Alokasi Dana Kelurahan & Infrastruktur Lingkungan Kec. Rungkut', 14800000000.00, 8900000000.00, (int) $sumber['ADK'], LevelPembelanjaan::Kecamatan, false, null, 'https://surabaya.go.id/adk/2026/rungkut');
        $progTegalsari = $this->upsertProgram($instansi['kec_tegalsari']->id, $w['357805']->id, 2026, 'ADK-357805-2026', 'Pemeliharaan Saluran & Penerangan Kampung Kec. Tegalsari', 9600000000.00, 5400000000.00, (int) $sumber['ADK'], LevelPembelanjaan::Kecamatan, false, null, 'https://surabaya.go.id/adk/2026/tegalsari');
        $progSukolilo = $this->upsertProgram($instansi['kec_sukolilo']->id, $w['357809']->id, 2026, 'ADK-357809-2026', 'Alokasi Dana Kelurahan & Drainase Kampung Kec. Sukolilo', 16200000000.00, 9400000000.00, (int) $sumber['ADK'], LevelPembelanjaan::Kecamatan, false, null, 'https://surabaya.go.id/adk/2026/sukolilo');

        // ==================== LAPIS 6: DESA (APBDes -> linked via transfer_id anti double-count) ====================
        $progDesa = $this->upsertProgram($instansi['pemdes']->id, ($desaWilayah ?? $w['3515'])->id, 2026, 'APBDES-DD-2026', 'Pembangunan Jalan Usaha Tani & Ketahanan Pangan Desa (APBDes)', 1150000000.00, 780000000.00, (int) $sumber['DANA_DESA'], LevelPembelanjaan::Desa, false, $trfDanaDesa->id, 'https://sid.kemendesa.go.id/apbdes/2026');

        // ==================== LAPIS 7: RT/RW & PENERIMA MANFAAT ====================
        $progRtrw = $this->upsertProgram($instansi['kec_rungkut']->id, $w['3578']->id, 2026, 'HIBAH-RTRW-3578-2026', 'Bantuan Operasional RT/RW & Pemberdayaan Warga Surabaya', 42000000000.00, 28500000000.00, (int) $sumber['HIBAH_RTRW'], LevelPembelanjaan::RtRw, false, null, 'https://surabaya.go.id/hibah/2026/rtrw');

        // ==================== KEGIATAN (PROYEK, OPERASIONAL, HIBAH/BANSOS) ====================
        $kegProyekIkn = $this->upsertKegiatan($progKaltimIkn->id, 'KEG-IKN-01', 'Pembangunan Jalan Sumbu Kebangsaan Tahap II', 85000000000.00, 42000000000.00, JenisKegiatan::Proyek, 'https://ikn.go.id/proyek/2026/jalan-sumbu');
        $kegProyekJatim = $this->upsertKegiatan($progJatimJalan->id, 'KEG-JATIM-01', 'Rekonstruksi Ruas Jalan Provinsi Surabaya–Mojokerto', 32500000000.00, 18900000000.00, JenisKegiatan::Proyek, 'https://lpse.jatimprov.go.id/eproc4/lelang/202601');
        $kegProyekDki = $this->upsertKegiatan($progDkiTrans->id, 'KEG-DKI-01', 'Revitalisasi Halte & Jalur Integrasi Transjakarta Koridor 9', 28400000000.00, 15200000000.00, JenisKegiatan::Proyek, 'https://lpse.jakarta.go.id/eproc4/lelang/202609');
        $kegProyekJabar = $this->upsertKegiatan($progJabarJalan->id, 'KEG-JABAR-01', 'Peningkatan Jalan Provinsi Ruas Bandung–Garut', 24600000000.00, 12100000000.00, JenisKegiatan::Proyek, 'https://lpse.jabarprov.go.id/eproc4/lelang/202605');
        $kegProyekSby = $this->upsertKegiatan($progSbyJalan->id, 'KEG-SBY-01', 'Peningkatan Jalan & Saluran Drainase Koridor Rungkut', 18500000000.00, 11200000000.00, JenisKegiatan::Proyek, 'https://lpse.surabaya.go.id/eproc4/lelang/2026101');
        $kegProyekPier = $this->upsertKegiatan($progPasuruan->id, 'KEG-PIER-01', 'Pembangunan Infrastruktur Jalan Kawasan PIER II Pasuruan', 2484487376.00, null, JenisKegiatan::Proyek, 'https://eproc.sier.id/lelang/10104960000');
        $kegProyekKec = $this->upsertKegiatan($progRungkut->id, 'KEG-RK-01', 'Peningkatan Jalan Paving & Saluran RW Kecamatan Rungkut', 1450000000.00, 890000000.00, JenisKegiatan::Proyek, 'https://surabaya.go.id/adk/2026/rungkut/keg-01');
        $kegProyekSukolilo = $this->upsertKegiatan($progSukolilo->id, 'KEG-SKL-01', 'Peningkatan Saluran Drainase & Jalan Lingkungan Keputih–Klampis Kec. Sukolilo', 1280000000.00, 740000000.00, JenisKegiatan::Proyek, 'https://surabaya.go.id/adk/2026/sukolilo/keg-01');
        $kegProyekMbg = $this->upsertKegiatan($progMbg->id, 'KEG-MBG-PKT-01', 'Pengadaan Paket Gizi & Sarana Dapur SPPG Makan Bergizi Gratis (MBG) Nasional', 1250000000000.00, 540000000000.00, JenisKegiatan::Proyek, 'https://bgn.go.id/pengadaan/2026/mbg-nasional');
        $kegProyekTransJawa = $this->upsertKegiatan($progJalanNas->id, 'KEG-TJ-01', 'Preservasi Jalan Nasional Koridor Pantura & Trans-Jawa', 420000000000.00, 215000000000.00, JenisKegiatan::Proyek, 'https://binamarga.pu.go.id/pengadaan/2026/trans-jawa');
        $kegProyekDesa = $this->upsertKegiatan($progDesa->id, 'KEG-DESA-01', 'Rabat Beton Jalan Usaha Tani & Saluran Irigasi Desa', 485000000.00, 320000000.00, JenisKegiatan::Proyek, 'https://sid.kemendesa.go.id/apbdes/2026/keg-01');

        // Moda Anggaran (non-proyek: operasional, gaji, perjalanan)
        $this->upsertKegiatan($progMbg->id, 'KEG-MBG-OP-01', 'Operasional Dapur Satuan Pelayanan Pemenuhan Gizi (SPPG)', 12400000000000.00, 5600000000000.00, JenisKegiatan::Operasional, 'https://anggaran.kemenkeu.go.id/apbn-2026/mbg-sppg');
        $this->upsertKegiatan($progJatimPend->id, 'KEG-JATIM-GAJI-01', 'Belanja Gaji & Tunjangan Guru ASN SMA/SMK Jawa Timur', 2180000000000.00, 1450000000000.00, JenisKegiatan::Gaji, 'https://bpkad.jatimprov.go.id/apbd-2026/gaji-guru');
        $this->upsertKegiatan($progSbyKes->id, 'KEG-SBY-OP-01', 'Operasional 63 Puskesmas & Pengadaan Bahan Habis Pakai', 285000000000.00, 192000000000.00, JenisKegiatan::Operasional, 'https://surabaya.go.id/apbd/2026/dinkes-op');
        $this->upsertKegiatan($progSbyJalan->id, 'KEG-SBY-PD-01', 'Perjalanan Dinas Koordinasi Teknis Infrastruktur Daerah', 1450000000.00, 820000000.00, JenisKegiatan::Perjalanan, 'https://surabaya.go.id/apbd/2026/dsdabm-pd');

        // Moda Penerima Manfaat (Lapis 6-7: hibah & bansos)
        $kegHibahRt = $this->upsertKegiatan($progRtrw->id, 'KEG-RTRW-01', 'Bantuan Operasional Bulanan RT & RW Kota Surabaya', 42000000000.00, 28500000000.00, JenisKegiatan::Hibah, 'https://surabaya.go.id/hibah/2026/rtrw');
        $kegBansosMbg = $this->upsertKegiatan($progMbg->id, 'KEG-MBG-PM-01', 'Penyaluran Paket Gizi Siswa Sekolah Dasar & Ibu Hamil', 38500000000000.00, 16200000000000.00, JenisKegiatan::Bansos, 'https://bgn.go.id/penyaluran/2026');
        $kegHibahDesa = $this->upsertKegiatan($progDesa->id, 'KEG-DESA-HB-01', 'Bantuan Langsung Tunai (BLT) & Hibah Kelompok Tani Desa', 265000000.00, 198000000.00, JenisKegiatan::Bansos, 'https://sid.kemendesa.go.id/apbdes/2026/blt');

        $this->upsertPenerima($kegHibahRt->id, 'RT 01–RT 08 RW 03 Kelurahan Rungkut Kidul', 'rt', 8, 96000000.00, '2026', $w['357803']->id, 'https://surabaya.go.id/hibah/2026/rungkut-rw03');
        $this->upsertPenerima($kegHibahRt->id, 'RT 01–RT 06 RW 02 Kelurahan Keputih Kec. Sukolilo', 'rt', 6, 72000000.00, '2026', $w['357809']->id, 'https://surabaya.go.id/hibah/2026/sukolilo-rw02');
        $this->upsertPenerima($kegHibahRt->id, 'RW 01–RW 05 Kelurahan Keputran Kec. Tegalsari', 'rw', 5, 120000000.00, '2026', $w['357805']->id, 'https://surabaya.go.id/hibah/2026/tegalsari-rw');
        $this->upsertPenerima($kegBansosMbg->id, 'Kelompok Siswa SD Negeri Wilayah Kota Surabaya (Anonim)', 'individu_anonim', 48200, 144600000000.00, '2026-S1', $w['3578']->id, 'https://bgn.go.id/penyaluran/2026/surabaya');
        $this->upsertPenerima($kegHibahDesa->id, 'Kelompok Tani Makmur Sejahtera & 45 KPM BLT Desa', 'kelompok', 45, 162000000.00, '2026', ($desaWilayah ?? $w['3515'])->id, 'https://sid.kemendesa.go.id/apbdes/2026/blt');

        // ==================== PENYEDIA (ZERO RAW NPWP -> HMAC ONLY) ====================
        $penyediaA = $this->upsertPenyedia('PT Karya Konstruksi Nusantara', 'PT', 'Jl. Ahmad Yani No. 142, Surabaya', $w['3578']->id, '01.234.567.8-609.000');
        $penyediaB = $this->upsertPenyedia('CV Bina Persada Jaya', 'CV', 'Jl. Raya Waru No. 28, Sidoarjo', $w['3515']->id, '02.345.678.9-617.000');
        $penyediaC = $this->upsertPenyedia('PT Delta Infrastruktur Mandiri', 'PT', 'Jl. HR Muhammad Kav. 18, Surabaya', $w['3578']->id, '03.456.789.0-604.000');
        $penyediaD = $this->upsertPenyedia('PT Borneo Karya Infrastruktur', 'PT', 'Jl. Jenderal Sudirman No. 55, Balikpapan', $w['64']->id, '04.567.890.1-721.000');

        // ==================== HARGA ACUAN SHBJ & E-KATALOG ====================
        $this->seedHargaAcuan($w['00']->id, 2026, 'https://katalog.inaproc.id/standar/2026');
        $this->seedHargaAcuan($w['3578']->id, 2026, 'https://surabaya.go.id/shbj/2026');
        $this->seedHargaAcuan($w['3514']->id, 2026, 'https://pasuruankab.go.id/shbj/2026');
        $this->seedHargaAcuan($w['357803']->id, 2026, 'https://surabaya.go.id/shbj/2026');
        $this->seedHargaAcuan($w['357809']->id, 2026, 'https://surabaya.go.id/shbj/2026');
        $this->seedHargaAcuan(($desaWilayah ?? $w['3515'])->id, 2026, 'https://sidoarjokab.go.id/shbj/2026');

        // ==================== PAKET PENGADAAN LINTAS LEVEL ====================
        // 0A. Nasional (APBN Pusat -> wilayah 00 Indonesia: MBG & Trans-Jawa)
        $pktMbg = $this->upsertPaket([
            'lpse_kode' => 'lpse_bgn',
            'kode_paket' => '10000012026',
            'tahun' => 2026,
            'nama' => 'Pengadaan Paket Gizi & Sarana Dapur SPPG Program Makan Bergizi Gratis (MBG) Nasional',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::EPurchasing,
            'pagu' => 1250000000000.00,
            'hps' => 1235000000000.00,
            'nilai_kontrak' => 1218000000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['bgn']->id,
            'kegiatan_id' => $kegProyekMbg->id,
            'sumber_dana_id' => (int) $sumber['APBN'],
            'satker' => 'Deputi Bidang Penyediaan dan Penyaluran — Badan Gizi Nasional',
            'ppk_inisial' => PiiSanitizer::toInitials('Dr. Ahmad Fauzi, M.Si.'),
            'lokasi_text' => 'Nasional — 38 Provinsi (Satuan Pelayanan Pemenuhan Gizi)',
            'wilayah_id' => $w['00']->id,
            'presisi_lokasi' => PresisiLokasi::Provinsi,
            'jadwal_mulai' => '2026-01-10',
            'jadwal_selesai' => '2026-12-20',
            'sumber_url' => 'https://lpse.bgn.go.id/eproc4/lelang/10000012026',
        ], 106.8272, -6.1751);

        $pktTransJawa = $this->upsertPaket([
            'lpse_kode' => 'lpse_pupr',
            'kode_paket' => '10000022026',
            'tahun' => 2026,
            'nama' => 'Preservasi & Peningkatan Jalan Nasional Koridor Pantura dan Trans-Jawa',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 420000000000.00,
            'hps' => 415500000000.00,
            'nilai_kontrak' => 408200000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['pupr']->id,
            'kegiatan_id' => $kegProyekTransJawa->id,
            'sumber_dana_id' => (int) $sumber['APBN'],
            'satker' => 'Direktorat Preservasi Jalan — Ditjen Bina Marga Kementerian PU',
            'ppk_inisial' => PiiSanitizer::toInitials('Ir. Rahmat Hidayat, M.T.'),
            'lokasi_text' => 'Koridor Jalan Nasional Jawa Barat — Jawa Tengah — Jawa Timur',
            'wilayah_id' => $w['00']->id,
            'presisi_lokasi' => PresisiLokasi::Provinsi,
            'jadwal_mulai' => '2026-02-01',
            'jadwal_selesai' => '2026-12-15',
            'sumber_url' => 'https://lpse.pu.go.id/eproc4/lelang/10000022026',
        ], 110.3695, -7.0051);

        $docTransRab = $this->upsertDokumen($pktTransJawa->id, 'rab', 'RAB Preservasi Jalan Nasional Koridor Trans-Jawa', 'https://lpse.pu.go.id/docs/10000022026-rab.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $this->seedRabItems($pktTransJawa->id, $docTransRab->id, [
            ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC Terpasang', 'ton', 165000, 1620000.00],
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix', 'm3', 82000, 1180000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 240000, 185000.00],
        ]);
        $this->upsertDokumen($pktMbg->id, 'pengumuman', 'Spesifikasi Teknis & Paket e-Katalog MBG Nasional 2026', 'https://lpse.bgn.go.id/docs/10000012026.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Portal);
        $this->upsertPeserta($pktTransJawa->id, $penyediaD->id, 408200000000.00, 408200000000.00, 'Pemenang Tender', true);
        // 1. Nasional / IKN (Lapis 1 - Pin Merah)
        $pktIkn = $this->upsertPaket([
            'lpse_kode' => 'lpse_ikn',
            'kode_paket' => '10900112026',
            'tahun' => 2026,
            'nama' => 'Pembangunan Jalan Sumbu Kebangsaan & Utilitas Terpadu KIPP IKN Tahap II',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 85000000000.00,
            'hps' => 84120000000.00,
            'nilai_kontrak' => 82950000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['oikn']->id,
            'kegiatan_id' => $kegProyekIkn->id,
            'sumber_dana_id' => (int) $sumber['APBN'],
            'satker' => 'Satker Pelaksanaan Prasarana Permukiman IKN',
            'ppk_inisial' => PiiSanitizer::toInitials('Ir. Hendra Wijaya, M.T.'),
            'lokasi_text' => 'Kawasan Inti Pusat Pemerintahan (KIPP), Penajam Paser Utara, Kalimantan Timur',
            'wilayah_id' => $w['64']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-02-15',
            'jadwal_selesai' => '2026-12-20',
            'sumber_url' => 'https://lpse.pu.go.id/eproc4/lelang/10900112026',
        ], 116.7094, -0.9619);

        // 2. Provinsi Jawa Timur (Lapis 3 - Pin Ungu)
        $pktJatim = $this->upsertPaket([
            'lpse_kode' => 'lpse_jatim',
            'kode_paket' => '1035022026',
            'tahun' => 2026,
            'nama' => 'Rekonstruksi & Pelebaran Ruas Jalan Provinsi Surabaya–Mojokerto (Segmen Krian)',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 32500000000.00,
            'hps' => 32100000000.00,
            'nilai_kontrak' => 31800000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['pu_jatim']->id,
            'kegiatan_id' => $kegProyekJatim->id,
            'sumber_dana_id' => (int) $sumber['APBD_PROV'],
            'satker' => 'UPT Pengelolaan Jalan dan Jembatan Surabaya — Dinas PU Bina Marga Jatim',
            'ppk_inisial' => PiiSanitizer::toInitials('Drs. Bambang Sutrisno, M.M.'),
            'lokasi_text' => 'Ruas Provinsi Km 24–Km 31, Jawa Timur',
            'wilayah_id' => $w['35']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-03-01',
            'jadwal_selesai' => '2026-12-15',
            'sumber_url' => 'https://lpse.jatimprov.go.id/eproc4/lelang/1035022026',
        ], 112.5760, -7.4120);

        // 3. Provinsi DKI Jakarta (Lapis 3 - Pin Ungu)
        $this->upsertPaket([
            'lpse_kode' => 'lpse_dki',
            'kode_paket' => '1031092026',
            'tahun' => 2026,
            'nama' => 'Revitalisasi Halte & Akses Pejalan Kaki Koridor 9 DKI Jakarta',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 28400000000.00,
            'hps' => 28100000000.00,
            'nilai_kontrak' => 27900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['dishub_dki']->id,
            'kegiatan_id' => $kegProyekDki->id,
            'sumber_dana_id' => (int) $sumber['APBD_PROV'],
            'satker' => 'Unit Pengelola Angkutan Jalan DKI Jakarta',
            'ppk_inisial' => PiiSanitizer::toInitials('Rina Kusuma, S.T., M.T.'),
            'lokasi_text' => 'Jl. Letjen MT Haryono — Pancoran, Jakarta Selatan',
            'wilayah_id' => $w['31']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-04-01',
            'jadwal_selesai' => '2026-12-10',
            'sumber_url' => 'https://lpse.jakarta.go.id/eproc4/lelang/1031092026',
        ], 106.8456, -6.2420);

        // 4. Provinsi Jawa Barat (Lapis 3 - Pin Ungu)
        $this->upsertPaket([
            'lpse_kode' => 'lpse_jabar',
            'kode_paket' => '1032052026',
            'tahun' => 2026,
            'nama' => 'Peningkatan Struktur Jalan Provinsi Ruas Bandung–Garut',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 24600000000.00,
            'hps' => 24350000000.00,
            'nilai_kontrak' => 24100000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['pu_jabar']->id,
            'kegiatan_id' => $kegProyekJabar->id,
            'sumber_dana_id' => (int) $sumber['APBD_PROV'],
            'satker' => 'UPTD Pengelolaan Jalan Wilayah IV Jawa Barat',
            'ppk_inisial' => PiiSanitizer::toInitials('Dedi Kurniawan, S.T.'),
            'lokasi_text' => 'Ruas Rancaekek–Nagreg, Jawa Barat',
            'wilayah_id' => $w['32']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-03-10',
            'jadwal_selesai' => '2026-11-30',
            'sumber_url' => 'https://lpse.jabarprov.go.id/eproc4/lelang/1032052026',
        ], 107.8210, -6.9950);

        // 5. Kab. Pasuruan — KAWASAN PIER (Mirrors Screenshot 2 LPSE detail!)
        $pktPier = $this->upsertPaket([
            'lpse_kode' => 'lpse_sier',
            'kode_paket' => '10104960000',
            'tahun' => 2026,
            'nama' => 'Pembangunan Infrastruktur Jalan, SAH dan SAI Jl. Kraton Industri III (Sisi Timur) Reservoir PIER II di Kawasan PIER',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 2484487376.00,
            'hps' => 2484487375.94,
            'nilai_kontrak' => 2410000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['sier']->id,
            'kegiatan_id' => $kegProyekPier->id,
            'sumber_dana_id' => (int) $sumber['BUMN'],
            'satker' => 'DIV UMUM DAN PENGADAAN PT SIER',
            'ppk_inisial' => PiiSanitizer::toInitials('Agus Prasetyo, S.T.'),
            'lokasi_text' => 'KAWASAN PIER — Kabupaten Pasuruan, Jawa Timur',
            'wilayah_id' => $w['3514']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-11-25',
            'jadwal_selesai' => '2027-04-30',
            'sumber_url' => 'https://eproc.sier.id/eproc4/lelang/10104960000/pengumumanlelang',
        ], 112.8336, -7.6453);

        // 6. Kota Surabaya — Flagship Jalan & Drainase (4,95 M + lengkap 6 item RAB vs SHBJ/e-Katalog!)
        $pktSbyMain = $this->upsertPaket([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => '10154241000',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Jalan Raya & Saluran Drainase Box Culvert Koridor Rungkut Madya',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 4950000000.00,
            'hps' => 4920000000.00,
            'nilai_kontrak' => 4930000000.00, // ~99.6% pagu -> triggers kontrak_mendekati_pagu!
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['dsdabm_sby']->id,
            'kegiatan_id' => $kegProyekSby->id,
            'sumber_dana_id' => (int) $sumber['APBD_KABKOTA'],
            'satker' => 'Bidang Jalan dan Jembatan — DSDABM Kota Surabaya',
            'ppk_inisial' => PiiSanitizer::toInitials('Ir. Budi Santoso, M.T.'),
            'lokasi_text' => 'Jl. Rungkut Madya Km 1,2–Km 3,4, Kota Surabaya',
            'wilayah_id' => $w['3578']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-02-01',
            'jadwal_selesai' => '2026-10-15', // Past 2026-12-05 -> triggers tenggat_terlampaui!
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10154241000/pengumumanlelang',
        ], 112.7830, -7.3285);

        // 7. Kota Surabaya — Normalisasi Pompa Banjir (tanpa realisasi & tanpa RAB -> demokan PPID!)
        $pktSbyPompa = $this->upsertPaket([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => '10154288000',
            'tahun' => 2026,
            'nama' => 'Pembangunan Rumah Pompa Banjir & Pintu Air Saluran Kalimas Tengah',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 7200000000.00,
            'hps' => 7080000000.00,
            'nilai_kontrak' => 6950000000.00,
            'status' => StatusPaket::Selesai,
            'instansi_id' => $instansi['dsdabm_sby']->id,
            'kegiatan_id' => $kegProyekSby->id,
            'sumber_dana_id' => (int) $sumber['APBD_KABKOTA'],
            'satker' => 'Bidang Drainase — DSDABM Kota Surabaya',
            'ppk_inisial' => PiiSanitizer::toInitials('Siti Rahmawati, S.T.'),
            'lokasi_text' => 'Kawasan Kalimas Tengah, Surabaya',
            'wilayah_id' => $w['3578']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-01-20',
            'jadwal_selesai' => '2026-09-30',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10154288000/pengumumanlelang',
        ], 112.7435, -7.2590);

        // 7B. Kota Surabaya — RSUD Eka Candrarini (Mirrors user's LPSE screenshot: Kode 11268198000, RUP 67847635)
        $instansiRsudEka = $this->upsertInstansi('RSUD Eka Candrarini Kota Surabaya', 'blu', $w['3578']->id, 'surabaya.go.id');
        $kegRsudEka = $this->upsertKegiatan(
            $progSbyKes->id,
            'RUP-67847635',
            'Rehabilitasi Ringan Bangunan Bertingkat (30%) RSUD Eka Candrarini — Jl. Medokan Asri Tengah No. 2',
            485298603.00,
            null,
            JenisKegiatan::Proyek,
            'https://lpse.surabaya.go.id/eproc4/nontender/11268198000/pengumumanpl',
        );
        $pktRsudEka = $this->upsertPaket([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => '11268198000',
            'tahun' => 2026,
            'nama' => 'Rehab Ringan Bangunan Bertingkat (30%) - Pengecatan Dinding Luar Gedung (RUP 67847635)',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::PengadaanLangsung,
            'pagu' => 485298603.00,
            'hps' => 223439600.00,
            'nilai_kontrak' => null,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansiRsudEka->id,
            'kegiatan_id' => $kegRsudEka->id,
            'sumber_dana_id' => (int) $sumber['APBD_KABKOTA'],
            'satker' => 'RSUD Eka Candrarini — Pemerintah Kota Surabaya (Kontrak Harga Satuan)',
            'ppk_inisial' => null,
            'lokasi_text' => 'RSUD Eka Candrarini — Jl. Medokan Asri Tengah No. 2, Kota Surabaya',
            'wilayah_id' => $w['3578']->id,
            'presisi_lokasi' => PresisiLokasi::Koordinat,
            'jadwal_mulai' => '2026-12-03',
            'jadwal_selesai' => '2026-12-30',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/nontender/11268198000/pengumumanpl',
        ], 112.7968, -7.3264);

        $docRsudSpek = $this->upsertDokumen(
            $pktRsudEka->id,
            'pengumuman',
            'Spektek Pengecatan Dinding Gedung.pdf (RUP 67847635)',
            'https://lpse.surabaya.go.id/eproc4/nontender/11268198000/pengumumanpl',
            StatusAksesDokumen::Terbuka,
            ProvenanceLabel::Portal,
        );
        $this->seedJadwalTahap($pktRsudEka->id, [
            [1, 'Pembuatan & Pengumuman Pengadaan Langsung', '2026-12-03 08:00:00', '2026-12-03 16:00:00', 0],
            [2, 'Upload Dokumen Penawaran (Tahap Saat Ini)', '2026-12-04 08:00:00', '2026-12-08 15:00:00', 0],
            [3, 'Evaluasi Administrasi, Teknis & Harga', '2026-12-09 09:00:00', '2026-12-11 16:00:00', 0],
            [4, 'Penetapan Penyedia & SPK (Kontrak Harga Satuan)', '2026-12-12 09:00:00', '2026-12-30 17:00:00', 0],
        ]);
        $this->seedRabItems($pktRsudEka->id, $docRsudSpek->id, [
            ['SHBJ-CAT-EKS', 'Cat Dinding Eksterior Weatherproof 2 Lapis', 'm2', 1680, 62500.00],
            ['SHBJ-CAT-ALK', 'Cat Dasar Alkali Resisting Primer / Sealer', 'm2', 1680, 21000.00],
            ['SHBJ-CAT-PLM', 'Persiapan Permukaan, Pengelupasan Cat Lama & Plamir', 'm2', 1680, 16500.00],
            ['SHBJ-SCF-K3', 'Sewa Perancah (Scaffolding) & Keselamatan Kerja K3 Gedung', 'set', 120, 215000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 169.37, 175000.00],
        ], ProvenanceLabel::Sistem);

        // 8. Kecamatan Rungkut (Lapis 5 - Pin Kuning)
        $pktKecRungkut = $this->upsertPaket([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => '10154991000',
            'tahun' => 2026,
            'nama' => 'Peningkatan Jalan Paving & Saluran U-Ditch RW 03 Kelurahan Rungkut Kidul',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::PengadaanLangsung,
            'pagu' => 485000000.00,
            'hps' => 478000000.00,
            'nilai_kontrak' => 472500000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['kec_rungkut']->id,
            'kegiatan_id' => $kegProyekKec->id,
            'sumber_dana_id' => (int) $sumber['ADK'],
            'satker' => 'Kecamatan Rungkut — Alokasi Dana Kelurahan',
            'ppk_inisial' => PiiSanitizer::toInitials('Eko Wahyudi, S.Sos.'),
            'lokasi_text' => 'RW 03 Kelurahan Rungkut Kidul, Kec. Rungkut, Surabaya',
            'wilayah_id' => $w['357803']->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'jadwal_mulai' => '2026-05-01',
            'jadwal_selesai' => '2026-11-10',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10154991000',
        ], 112.7920, -7.3220);

        // 8B. Kecamatan Sukolilo (Lapis 5 - Pin Kuning)
        $pktKecSukolilo = $this->upsertPaket([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => '10154998000',
            'tahun' => 2026,
            'nama' => 'Peningkatan Saluran Drainase & Jalan Lingkungan Keputih–Klampis Kec. Sukolilo',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::TenderCepat,
            'pagu' => 1280000000.00,
            'hps' => 1265000000.00,
            'nilai_kontrak' => 1248000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['kec_sukolilo']->id,
            'kegiatan_id' => $kegProyekSukolilo->id,
            'sumber_dana_id' => (int) $sumber['ADK'],
            'satker' => 'Kecamatan Sukolilo — Alokasi Dana Kelurahan',
            'ppk_inisial' => PiiSanitizer::toInitials('Hendro Saputro, S.T.'),
            'lokasi_text' => 'Kelurahan Keputih & Klampis Ngasem, Kec. Sukolilo, Surabaya',
            'wilayah_id' => $w['357809']->id,
            'presisi_lokasi' => PresisiLokasi::Kecamatan,
            'jadwal_mulai' => '2026-04-05',
            'jadwal_selesai' => '2026-11-25',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10154998000',
        ], 112.7944, -7.2892);

        $this->upsertPeserta($pktKecSukolilo->id, $penyediaB->id, 1248000000.00, 1248000000.00, 'Pemenang Tender Cepat', true);
        $this->upsertPeserta($pktKecSukolilo->id, $penyediaC->id, 1261000000.00, 1261000000.00, 'Lulus — Peringkat 2', false);
        $docSklRab = $this->upsertDokumen($pktKecSukolilo->id, 'rab', 'RAB Saluran Drainase Keputih–Klampis Kec. Sukolilo', 'https://surabaya.go.id/adk/2026/sukolilo/rab.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $this->seedRabItems($pktKecSukolilo->id, $docSklRab->id, [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 1850, 88000.00],
            ['SHBJ-UDT-80', 'Box Culvert / U-Ditch Precast 80x80', 'unit', 310, 1890000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 1600, 182000.00],
        ]);

        // 9. Desa (Lapis 6 APBDes - Pin Hijau)
        $pktDesa = $this->upsertPaket([
            'lpse_kode' => 'apbdes_sidoarjo',
            'kode_paket' => 'APBDES-2026-001',
            'tahun' => 2026,
            'nama' => 'Rabat Beton Jalan Usaha Tani Dusun Krajan & Saluran Irigasi Desa (Dana Desa)',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Swakelola,
            'pagu' => 485000000.00,
            'hps' => 480000000.00,
            'nilai_kontrak' => 476000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi['pemdes']->id,
            'kegiatan_id' => $kegProyekDesa->id,
            'sumber_dana_id' => (int) $sumber['DANA_DESA'],
            'satker' => 'Tim Pelaksana Kegiatan (TPK) Desa',
            'ppk_inisial' => PiiSanitizer::toInitials('H. Slamet Riyadi'),
            'lokasi_text' => 'Dusun Krajan RT 02/RW 01, Desa '.$this->safeName($desaWilayah?->nama ?? 'Sukodono'),
            'wilayah_id' => ($desaWilayah ?? $w['3515'])->id,
            'presisi_lokasi' => PresisiLokasi::Desa,
            'jadwal_mulai' => '2026-04-15',
            'jadwal_selesai' => '2026-12-28',
            'sumber_url' => 'https://sid.kemendesa.go.id/apbdes/2026/rabat-beton',
        ], 112.6850, -7.4620);

        // ==================== PESERTA, KONTRAK, PEMBAYARAN, JADWAL, DOKUMEN & RAB ====================
        // Flagship Surabaya Main (4,95 M) -> lengkap peserta, jadwal, kontrak, pembayaran, dokumen, dan 6 item RAB!
        $this->upsertPeserta($pktSbyMain->id, $penyediaA->id, 4930000000.00, 4930000000.00, 'Lulus Kualifikasi & Teknis', true);
        $this->upsertPeserta($pktSbyMain->id, $penyediaB->id, 4942000000.00, 4942000000.00, 'Lulus — Peringkat 2', false);
        $this->upsertPeserta($pktSbyMain->id, $penyediaC->id, 4948500000.00, null, 'Gugur Evaluasi Teknis', false);

        $docSbyKontrak = $this->upsertDokumen($pktSbyMain->id, 'kontrak', 'Surat Perjanjian Kontrak Rehabilitasi Jalan Rungkut Madya', 'https://lpse.surabaya.go.id/docs/10154241000-kontrak.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $docSbyRab = $this->upsertDokumen($pktSbyMain->id, 'rab', 'Rincian Anggaran Biaya (RAB) & BoQ Jalan Rungkut Madya', 'https://lpse.surabaya.go.id/docs/10154241000-rab.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $this->upsertDokumen($pktSbyMain->id, 'pengumuman', 'Uraian Singkat Pekerjaan & Pengumuman Pascakualifikasi', 'https://lpse.surabaya.go.id/docs/10154241000-uraian.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Portal);

        $kontrakSby = $this->upsertKontrak($pktSbyMain->id, $penyediaA->id, '620/142/KTR-BM/2026', 4930000000.00, '2026-02-05', '2026-02-10', '2026-10-15', $docSbyKontrak->id);
        $this->upsertPembayaran($kontrakSby->id, 'Termin 1 (Uang Muka 20%)', '2026-03-01', 986000000.00, 22.00, $docSbyKontrak->id);
        $this->upsertPembayaran($kontrakSby->id, 'Termin 2 (Progres Fisik 65%)', '2026-07-18', 2164000000.00, 68.00, $docSbyKontrak->id);

        $this->seedJadwalTahap($pktSbyMain->id, [
            [1, 'Pengumuman Pascakualifikasi', '2026-01-05 09:00:00', '2026-01-12 16:00:00', 0],
            [2, 'Upload Dokumen Penawaran', '2026-01-13 08:00:00', '2026-01-20 15:00:00', 1],
            [3, 'Evaluasi Administrasi, Kualifikasi & Harga', '2026-01-21 09:00:00', '2026-01-28 16:00:00', 0],
            [4, 'Penetapan & Pengumuman Pemenang', '2026-01-29 10:00:00', '2026-01-31 16:00:00', 0],
            [5, 'Penandatanganan Kontrak & Pelaksanaan', '2026-02-05 09:00:00', '2026-10-15 17:00:00', 0],
        ]);

        $this->seedRabItems($pktSbyMain->id, $docSbyRab->id, [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 4200, 95000.00], // Di atas acuan SHBJ Rp 68.500 (+38,7%)
            ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC Terpasang', 'ton', 980, 1850000.00], // Di atas acuan SHBJ Rp 1.480.000 (+25%)
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix', 'm3', 850, 1320000.00], // Di atas acuan SHBJ Rp 1.080.000 (+22,2%)
            ['SHBJ-BSI-12', 'Besi Beton Polos SNI', 'kg', 28000, 15200.00], // Dalam toleransi vs Rp 14.500 (+4,8%)
            ['SHBJ-UDT-80', 'Box Culvert / U-Ditch Precast 80x80', 'unit', 260, 1890000.00], // Dalam toleransi vs Rp 1.750.000 (+8%)
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 3100, 185000.00], // Dalam toleransi vs Rp 175.000 (+5,7%)
        ]);

        // Kawasan PIER Pasuruan (Screenshot 2) -> peserta, jadwal, Uraian Singkat PDF, dan 4 item RAB!
        $this->upsertPeserta($pktPier->id, $penyediaC->id, 2410000000.00, 2410000000.00, 'Lulus Kualifikasi & Teknis', true);
        $this->upsertPeserta($pktPier->id, $penyediaA->id, 2452000000.00, 2452000000.00, 'Lulus — Peringkat 2', false);
        $this->upsertPeserta($pktPier->id, $penyediaB->id, 2479000000.00, null, 'Evaluasi Harga', false);
        $docPierUraian = $this->upsertDokumen($pktPier->id, 'pengumuman', '5. Uraian Singkat Pekerjaan.pdf', 'https://eproc.sier.id/docs/10104960000-uraian-singkat.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Portal);
        $docPierRab = $this->upsertDokumen($pktPier->id, 'rab', 'Daftar Kuantitas & Harga (BoQ) Jl. Kraton Industri III PIER', 'https://eproc.sier.id/docs/10104960000-boq.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Portal);
        $this->seedJadwalTahap($pktPier->id, [
            [1, 'Pengumuman Pascakualifikasi', '2026-11-25 08:00:00', '2026-12-02 16:00:00', 0],
            [2, 'Pemberian Penjelasan (Aanwijzing)', '2026-12-03 10:00:00', '2026-12-03 14:00:00', 0],
            [3, 'Upload Dokumen Penawaran', '2026-12-04 08:00:00', '2026-12-11 15:00:00', 0],
        ]);
        $this->seedRabItems($pktPier->id, $docPierRab->id, [
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix', 'm3', 920, 1280000.00],
            ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC Terpasang', 'ton', 410, 1620000.00],
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 1800, 74000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 1650, 180000.00],
        ]);

        // Kecamatan Rungkut -> 3 item RAB + pemenang
        $this->upsertPeserta($pktKecRungkut->id, $penyediaB->id, 472500000.00, 472500000.00, 'Lulus Pengadaan Langsung', true);
        $docKecRab = $this->upsertDokumen($pktKecRungkut->id, 'rab', 'RAB Jalan Paving RW 03 Rungkut Kidul', 'https://surabaya.go.id/adk/2026/rungkut/rab.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $this->seedRabItems($pktKecRungkut->id, $docKecRab->id, [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 950, 86000.00],
            ['SHBJ-UDT-80', 'Box Culvert / U-Ditch Precast 80x80', 'unit', 120, 1820000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 720, 178000.00],
        ]);

        // Desa APBDes -> 3 item RAB swakelola desa
        $docDesaRab = $this->upsertDokumen($pktDesa->id, 'rab', 'RAB Swakelola Rabat Beton Jalan Usaha Tani Desa', 'https://sid.kemendesa.go.id/apbdes/2026/rab.pdf', StatusAksesDokumen::Terbuka, ProvenanceLabel::Resmi);
        $this->seedRabItems($pktDesa->id, $docDesaRab->id, [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 1400, 79500.00],
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix', 'm3', 210, 1140000.00],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 650, 165000.00],
        ]);

        // IKN & Jatim pemenang & kontrak (tanpa RAB untuk mendemokan kejujuran data)
        $this->upsertPeserta($pktIkn->id, $penyediaD->id, 82950000000.00, 82950000000.00, 'Pemenang Tender', true);
        $this->upsertKontrak($pktIkn->id, $penyediaD->id, 'IKN/KTR/011/2026', 82950000000.00, '2026-02-12', '2026-02-15', '2026-12-20', null);
        $this->upsertPeserta($pktJatim->id, $penyediaA->id, 31800000000.00, 31800000000.00, 'Pemenang Tender', true);
        $this->upsertKontrak($pktJatim->id, $penyediaA->id, 'JATIM/BM/022/2026', 31800000000.00, '2026-02-25', '2026-03-01', '2026-12-15', null);

        // Pompa Banjir Surabaya: sengaja TANPA dokumen kontrak/RAB -> memicu temuan dokumen_tidak_tersedia!
        $this->upsertPeserta($pktSbyPompa->id, $penyediaA->id, 6950000000.00, 6950000000.00, 'Pemenang Tender', true);

        // Contoh Partisipasi Warga & Tanggapan Resmi OPD (faktual, netral, tanpa PII)
        $this->seedCitizenAndOpdExamples(
            $pktRsudEka->id,
            $instansiRsudEka->id,
            $pktSbyPompa->id,
            $instansi['dsdabm_sby']->id,
            $pktKecSukolilo->id,
        );

        // Update coverage_registry untuk wilayah yang sudah berisi data terverifikasi
        foreach (['00', '31', '32', '35', '64', '3578', '3514', '3515'] as $kode) {
            if (! isset($w[$kode])) {
                continue;
            }
            DB::table('coverage_registry')->upsert([
                [
                    'wilayah_id' => $w[$kode]->id,
                    'tahun' => 2026,
                    'jenis_data' => 'paket',
                    'total_available' => (int) DB::table('paket')->where('tahun', 2026)->count(),
                    'total_expected' => null,
                    'coverage_pct' => null,
                    'status' => 'sebagian',
                    'sumber_url' => 'https://lpse.surabaya.go.id',
                    'diambil_pada' => $now,
                    'catatan_batasan' => 'Data demo terkurasi multi-lapis (APBN, APBD Provinsi, Kab/Kota, Kecamatan, Desa, RT/RW).',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ], ['wilayah_id', 'tahun', 'jenis_data'], ['total_available', 'status', 'sumber_url', 'diambil_pada', 'catatan_batasan', 'updated_at']);
        }
    }

    /** @param list<string> $codes @return array<string, Wilayah> */
    private function resolveWilayah(array $codes): array
    {
        $map = Wilayah::query()->whereIn('kode_bps', $codes)->get()->keyBy('kode_bps');
        $out = [];
        foreach ($codes as $code) {
            if (isset($map[$code])) {
                $out[$code] = $map[$code];
            }
        }

        return $out;
    }

    private function upsertInstansi(string $nama, string $tipe, ?int $wilayahId, ?string $domainEmail): Instansi
    {
        $normalized = Str::lower(trim($nama));

        return Instansi::query()->updateOrCreate(
            ['nama_normalized' => $normalized, 'tipe' => $tipe],
            [
                'nama' => $nama,
                'wilayah_id' => $wilayahId,
                'domain_email' => $domainEmail,
            ],
        );
    }

    private function upsertProgram(
        int $instansiId,
        ?int $wilayahId,
        int $tahun,
        string $kode,
        string $nama,
        float $pagu,
        ?float $realisasi,
        int $sumberDanaId,
        LevelPembelanjaan $level,
        bool $isTransfer,
        ?int $transferId,
        string $sumberUrl,
    ): Program {
        return Program::query()->updateOrCreate(
            [
                'instansi_id' => $instansiId,
                'tahun' => $tahun,
                'kode' => $kode,
                'level_pembelanjaan' => $level->value,
            ],
            [
                'wilayah_id' => $wilayahId,
                'nama' => $nama,
                'pagu' => $pagu,
                'realisasi' => $realisasi,
                'sumber_dana_id' => $sumberDanaId,
                'is_transfer' => $isTransfer,
                'transfer_id' => $transferId,
                'provenance_label' => ProvenanceLabel::Resmi,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => now(),
            ],
        );
    }

    private function upsertKegiatan(
        int $programId,
        string $kode,
        string $nama,
        float $pagu,
        ?float $realisasi,
        JenisKegiatan $jenis,
        string $sumberUrl,
    ): Kegiatan {
        return Kegiatan::query()->updateOrCreate(
            ['program_id' => $programId, 'kode' => $kode],
            [
                'nama' => $nama,
                'pagu' => $pagu,
                'realisasi' => $realisasi,
                'jenis' => $jenis,
                'provenance_label' => ProvenanceLabel::Resmi,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => now(),
            ],
        );
    }

    private function upsertPenerima(
        int $kegiatanId,
        string $namaPenerima,
        string $jenisPenerima,
        int $jumlah,
        float $nilai,
        string $periode,
        int $wilayahId,
        string $sumberUrl,
    ): void {
        PenerimaManfaat::query()->updateOrCreate(
            [
                'kegiatan_id' => $kegiatanId,
                'nama_penerima' => $namaPenerima,
                'periode' => $periode,
            ],
            [
                'jenis_penerima' => $jenisPenerima,
                'jumlah_penerima' => $jumlah,
                'nilai' => $nilai,
                'wilayah_id' => $wilayahId,
                'provenance_label' => ProvenanceLabel::Resmi,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => now(),
            ],
        );
    }

    private function upsertPenyedia(string $nama, string $bentukUsaha, string $alamat, int $wilayahId, string $rawNpwp): Penyedia
    {
        $hmac = PiiSanitizer::hmacNpwp($rawNpwp);

        return Penyedia::query()->updateOrCreate(
            ['npwp_hmac' => $hmac],
            [
                'nama' => $nama,
                'nama_normalized' => Str::lower(trim($nama)),
                'bentuk_usaha' => $bentukUsaha,
                'alamat' => $alamat,
                'wilayah_id' => $wilayahId,
            ],
        );
    }

    /** @param array<string, mixed> $attributes */
    private function upsertPaket(array $attributes, float $lng, float $lat): Paket
    {
        $now = now();
        $paket = Paket::query()->updateOrCreate(
            [
                'lpse_kode' => $attributes['lpse_kode'],
                'tahun' => $attributes['tahun'],
                'kode_paket' => $attributes['kode_paket'],
            ],
            array_merge($attributes, [
                'provenance_label' => ProvenanceLabel::Portal,
                'pertama_dilihat' => $now->copy()->subDays(14),
                'terakhir_dilihat' => $now,
                'hash_konten' => hash('sha256', $attributes['kode_paket'].'|'.$attributes['nama']),
            ]),
        );

        DB::statement(
            'UPDATE paket SET geom_titik = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
            [$lng, $lat, $paket->id],
        );

        return $paket;
    }

    private function upsertPeserta(int $paketId, int $penyediaId, ?float $penawaran, ?float $terkoreksi, string $kualifikasi, bool $menang): void
    {
        Peserta::query()->updateOrCreate(
            ['paket_id' => $paketId, 'penyedia_id' => $penyediaId],
            [
                'harga_penawaran' => $penawaran,
                'harga_terkoreksi' => $terkoreksi,
                'hasil_kualifikasi' => $kualifikasi,
                'menang' => $menang,
            ],
        );
    }

    private function upsertDokumen(int $paketId, string $tipe, string $judul, string $url, StatusAksesDokumen $status, ProvenanceLabel $prov): Dokumen
    {
        return Dokumen::query()->updateOrCreate(
            ['paket_id' => $paketId, 'tipe' => $tipe, 'judul' => $judul],
            [
                'url_asli' => $url,
                'mime_type' => 'application/pdf',
                'ukuran_bytes' => 245760,
                'status_akses' => $status,
                'provenance_label' => $prov,
                'diambil_pada' => now(),
            ],
        );
    }

    private function upsertKontrak(int $paketId, int $penyediaId, string $nomor, float $nilai, string $ttd, string $mulai, string $selesai, ?int $dokumenId): Kontrak
    {
        return Kontrak::query()->updateOrCreate(
            ['paket_id' => $paketId, 'nomor' => $nomor],
            [
                'penyedia_id' => $penyediaId,
                'nilai' => $nilai,
                'tanggal_ttd' => $ttd,
                'tanggal_mulai' => $mulai,
                'tanggal_selesai' => $selesai,
                'sumber_dokumen_id' => $dokumenId,
                'provenance_label' => ProvenanceLabel::Resmi,
            ],
        );
    }

    private function upsertPembayaran(int $kontrakId, string $termin, string $tanggal, float $nilai, float $progres, ?int $dokumenId): void
    {
        Pembayaran::query()->updateOrCreate(
            ['kontrak_id' => $kontrakId, 'termin' => $termin],
            [
                'tanggal' => $tanggal,
                'nilai' => $nilai,
                'progres_fisik_pct' => $progres,
                'sumber_dokumen_id' => $dokumenId,
                'provenance_label' => ProvenanceLabel::Resmi,
                'status_verifikasi' => 'resmi',
            ],
        );
    }

    /** @param list<array{0: int, 1: string, 2: string, 3: string, 4: int}> $stages */
    private function seedJadwalTahap(int $paketId, array $stages): void
    {
        foreach ($stages as [$urutan, $tahap, $mulai, $selesai, $perubahan]) {
            JadwalTahap::query()->updateOrCreate(
                ['paket_id' => $paketId, 'urutan' => $urutan],
                [
                    'tahap' => $tahap,
                    'mulai' => $mulai,
                    'selesai' => $selesai,
                    'perubahan_count' => $perubahan,
                ],
            );
        }
    }

    private function seedHargaAcuan(int $wilayahId, int $tahun, string $sumberUrl): void
    {
        $now = now();
        $refs = [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 68500.00, 'shbj_daerah'],
            ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC Terpasang', 'ton', 1480000.00, 'shbj_daerah'],
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix', 'm3', 1080000.00, 'shbj_daerah'],
            ['SHBJ-BSI-12', 'Besi Beton Polos SNI', 'kg', 14500.00, 'e_katalog'],
            ['SHBJ-UDT-80', 'Box Culvert / U-Ditch Precast 80x80', 'unit', 1750000.00, 'shbj_daerah'],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Operasional Lapangan', 'oh', 175000.00, 'shbj_daerah'],
            ['SHBJ-CAT-EKS', 'Cat Dinding Eksterior Weatherproof 2 Lapis', 'm2', 60000.00, 'shbj_daerah'],
            ['SHBJ-CAT-ALK', 'Cat Dasar Alkali Resisting Primer / Sealer', 'm2', 20500.00, 'shbj_daerah'],
            ['SHBJ-CAT-PLM', 'Persiapan Permukaan, Pengelupasan Cat Lama & Plamir', 'm2', 15800.00, 'shbj_daerah'],
            ['SHBJ-SCF-K3', 'Sewa Perancah (Scaffolding) & Keselamatan Kerja K3 Gedung', 'set', 210000.00, 'shbj_daerah'],
        ];

        foreach ($refs as [$kode, $uraian, $satuan, $harga, $jenis]) {
            $normalized = Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian);
            $exists = DB::table('harga_acuan')
                ->where('wilayah_id', $wilayahId)
                ->where('tahun', $tahun)
                ->where('kode', $kode)
                ->where('satuan', $satuan)
                ->first(['id']);

            if ($exists !== null) {
                DB::table('harga_acuan')->where('id', $exists->id)->update([
                    'harga' => $harga,
                    'jenis_acuan' => $jenis,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('harga_acuan')->insert([
                    'wilayah_id' => $wilayahId,
                    'tahun' => $tahun,
                    'kode' => $kode,
                    'uraian' => $uraian,
                    'uraian_normalized' => trim($normalized),
                    'satuan' => $satuan,
                    'harga' => $harga,
                    'jenis_acuan' => $jenis,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: float|int, 4: float}> $items */
    private function seedRabItems(int $paketId, int $dokumenId, array $items, ProvenanceLabel $provenance = ProvenanceLabel::Resmi): void
    {
        $now = now();
        foreach ($items as [$kode, $uraian, $satuan, $volume, $hargaSatuan]) {
            $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));
            $jumlah = round($volume * $hargaSatuan, 2);

            $exists = DB::table('rab_item')
                ->where('paket_id', $paketId)
                ->where('kode', $kode)
                ->first(['id']);

            if ($exists !== null) {
                DB::table('rab_item')->where('id', $exists->id)->update([
                    'uraian' => $uraian,
                    'uraian_normalized' => $normalized,
                    'satuan' => $satuan,
                    'volume' => $volume,
                    'harga_satuan' => $hargaSatuan,
                    'jumlah' => $jumlah,
                    'sumber_dokumen_id' => $dokumenId,
                    'provenance_label' => $provenance->value,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('rab_item')->insert([
                    'paket_id' => $paketId,
                    'kode' => $kode,
                    'uraian' => $uraian,
                    'uraian_normalized' => $normalized,
                    'satuan' => $satuan,
                    'volume' => $volume,
                    'harga_satuan' => $hargaSatuan,
                    'jumlah' => $jumlah,
                    'sumber_dokumen_id' => $dokumenId,
                    'provenance_label' => $provenance->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    private function safeName(string $name): string
    {
        return Str::title(Str::lower(trim($name)));
    }

    private function seedCitizenAndOpdExamples(
        int $rsudPaketId,
        int $rsudInstansiId,
        int $pompaPaketId,
        int $dsdabmInstansiId,
        int $sukoliloPaketId,
    ): void {
        $now = now();
        $laporanRows = [
            [
                'paket_id' => $rsudPaketId,
                'jenis' => 'kondisi_lapangan',
                'status_lapangan' => 'berjalan',
                'kategori_ketidaksesuaian' => null,
                'catatan' => 'Pemasangan perancah dan pengelupasan cat lama pada sisi timur gedung RSUD Eka Candrarini terlihat sedang berlangsung sesuai jadwal tahap kontrak.',
                'lat' => -7.3264100,
                'lng' => 112.7968100,
                'geohash' => 'qw8q0w7',
                'pelapor_fingerprint_hash' => hash('sha256', 'demo-laporan-rsud-eka-1'),
                'status_moderasi' => 'tampil',
                'alasan_moderasi' => null,
                'anonimisasi_pada' => $now->copy()->addDays(90),
            ],
            [
                'paket_id' => $pompaPaketId,
                'jenis' => 'pertanyaan',
                'status_lapangan' => 'selesai',
                'kategori_ketidaksesuaian' => 'dokumen_terbuka',
                'catatan' => 'Fisik rumah pompa Kalimas Tengah sudah berdiri dan beroperasi saat hujan deras, mohon publikasi tautan dokumen RAB dan rincian kontraknya di portal resmi.',
                'lat' => -7.2590200,
                'lng' => 112.7435100,
                'geohash' => 'qw8q29c',
                'pelapor_fingerprint_hash' => hash('sha256', 'demo-laporan-pompa-1'),
                'status_moderasi' => 'tampil',
                'alasan_moderasi' => null,
                'anonimisasi_pada' => $now->copy()->addDays(90),
            ],
            [
                'paket_id' => $sukoliloPaketId,
                'jenis' => 'kondisi_lapangan',
                'status_lapangan' => 'berjalan',
                'kategori_ketidaksesuaian' => null,
                'catatan' => 'Pemasangan box culvert U-Ditch di ruas Keputih–Klampis berjalan lancar; penutup saluran di depan akses gang warga sudah dirapikan kembali.',
                'lat' => -7.2892100,
                'lng' => 112.7944200,
                'geohash' => 'qw8q0z3',
                'pelapor_fingerprint_hash' => hash('sha256', 'demo-laporan-sukolilo-1'),
                'status_moderasi' => 'tampil',
                'alasan_moderasi' => null,
                'anonimisasi_pada' => $now->copy()->addDays(90),
            ],
        ];

        foreach ($laporanRows as $row) {
            $exists = DB::table('laporan_warga')
                ->where('paket_id', $row['paket_id'])
                ->where('pelapor_fingerprint_hash', $row['pelapor_fingerprint_hash'])
                ->exists();
            if (! $exists) {
                DB::table('laporan_warga')->insert([
                    ...$row,
                    'waktu_server' => $now->copy()->subDays(2),
                    'foto_json' => json_encode([], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $tanggapanRows = [
            [
                'objek_tipe' => 'paket',
                'objek_id' => $rsudPaketId,
                'instansi_id' => $rsudInstansiId,
                'isi' => 'Klarifikasi Pejabat Pengadaan RSUD Eka Candrarini: paket menggunakan Kontrak Harga Satuan sesuai standar HSP Kota Surabaya TA 2026; seluruh item pekerjaan diawasi konsultan pengawas dan BAST akan diunggah setelah serah terima.',
                'email_pengirim_hash' => hash('sha256', 'ppid@surabaya.go.id#rsud-eka'),
                'verifikasi' => 'domain',
                'tanggal_tanggapan' => $now->copy()->subDay(),
            ],
            [
                'objek_tipe' => 'paket',
                'objek_id' => $pompaPaketId,
                'instansi_id' => $dsdabmInstansiId,
                'isi' => 'Klarifikasi DSDABM Kota Surabaya: dokumen adendum kontrak dan laporan serah terima proyek Rumah Pompa Kalimas Tengah telah disiapkan untuk layanan keterbukaan informasi PPID Kota Surabaya.',
                'email_pengirim_hash' => hash('sha256', 'ppid@surabaya.go.id#dsdabm-pompa'),
                'verifikasi' => 'domain',
                'tanggal_tanggapan' => $now->copy()->subDay(),
            ],
        ];

        foreach ($tanggapanRows as $row) {
            $exists = DB::table('tanggapan_resmi')
                ->where('objek_tipe', $row['objek_tipe'])
                ->where('objek_id', $row['objek_id'])
                ->where('email_pengirim_hash', $row['email_pengirim_hash'])
                ->exists();
            if (! $exists) {
                DB::table('tanggapan_resmi')->insert([
                    ...$row,
                    'verify_token_hash' => null,
                    'dokumen_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
