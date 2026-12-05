<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\JadwalTahap;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Pembayaran;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Models\PipelineRun;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AntiDoubleCountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_apbn_to_dana_desa_to_apbdes_chain_is_never_double_counted(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $apbnId = (int) DB::table('sumber_dana')->where('kode', 'APBN')->value('id');
        $ddId = (int) DB::table('sumber_dana')->where('kode', 'DANA_DESA')->value('id');

        $instansiPusat = DB::table('instansi')->insertGetId([
            'nama' => 'Kementerian Keuangan',
            'nama_normalized' => 'kementerian keuangan',
            'tipe' => 'kementerian',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $instansiDesa = DB::table('instansi')->insertGetId([
            'nama' => 'Pemerintah Desa Contoh',
            'nama_normalized' => 'pemerintah desa contoh',
            'tipe' => 'pemdes',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Lapis 1/2: APBN mengirim transfer Dana Desa Rp900.000.000
        $transferProgramId = DB::table('program')->insertGetId([
            'instansi_id' => $instansiPusat,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'TRF-DD-01',
            'nama' => 'Transfer Dana Desa',
            'pagu' => 900000000,
            'sumber_dana_id' => $apbnId,
            'level_pembelanjaan' => 'pusat',
            'is_transfer' => true,
            'provenance_label' => 'portal',
            'sumber_url' => 'https://djpk.kemenkeu.go.id/test',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Lapis 6: Desa membelanjakan Rp900.000.000 (merujuk transfer_id)
        DB::table('program')->insert([
            'instansi_id' => $instansiDesa,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'APBDES-01',
            'nama' => 'Pembangunan Jalan Desa',
            'pagu' => 900000000,
            'sumber_dana_id' => $ddId,
            'level_pembelanjaan' => 'desa',
            'is_transfer' => false,
            'transfer_id' => $transferProgramId,
            'provenance_label' => 'resmi',
            'sumber_url' => 'https://desa.example.go.id/apbdes',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(BelanjaAggregationService::class);
        $result = $service->ringkasanPerLapis($surabayaId, 2026);

        $totalBelanja = array_sum(array_column($result['belanja_per_lapis'], 'total_pagu'));
        $totalTransfer = array_sum(array_column($result['transfer_terpisah'], 'total_pagu'));

        $this->assertSame(900000000.0, $totalBelanja);
        $this->assertSame(900000000.0, $totalTransfer);
        $this->assertCount(1, $result['belanja_per_lapis']);
        $this->assertSame('desa', $result['belanja_per_lapis'][0]['level_pembelanjaan']);
        $this->assertSame(0.0, $result['belanja_per_lapis'][0]['total_realisasi']);
        $this->assertCount(1, $result['transfer_terpisah']);
        $this->assertSame('pusat', $result['transfer_terpisah'][0]['level_pembelanjaan']);
    }

    public function test_non_transfer_parent_referenced_by_child_transfer_id_is_never_double_counted(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $apbnId = (int) DB::table('sumber_dana')->where('kode', 'APBN')->value('id');
        $ddId = (int) DB::table('sumber_dana')->where('kode', 'DANA_DESA')->value('id');

        $instansiProv = DB::table('instansi')->insertGetId([
            'nama' => 'Pemerintah Provinsi Jawa Timur',
            'nama_normalized' => 'pemerintah provinsi jawa timur',
            'tipe' => 'opd_provinsi',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $instansiDesa = DB::table('instansi')->insertGetId([
            'nama' => 'Pemerintah Desa Pelaksana',
            'nama_normalized' => 'pemerintah desa pelaksana',
            'tipe' => 'pemdes',
            'wilayah_id' => $surabayaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Edge case: parent ditandai is_transfer = false tetapi dirujuk child via transfer_id
        $parentId = DB::table('program')->insertGetId([
            'instansi_id' => $instansiProv,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'PROV-PARENT-01',
            'nama' => 'Program Induk Tanpa Flag Transfer',
            'pagu' => 900000000,
            'sumber_dana_id' => $apbnId,
            'level_pembelanjaan' => 'provinsi',
            'is_transfer' => false,
            'provenance_label' => 'portal',
            'sumber_url' => 'https://jatimprov.go.id/program/1',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('program')->insert([
            'instansi_id' => $instansiDesa,
            'wilayah_id' => $surabayaId,
            'tahun' => 2026,
            'kode' => 'DESA-CHILD-01',
            'nama' => 'Belanja Desa Rujukan Induk',
            'pagu' => 900000000,
            'sumber_dana_id' => $ddId,
            'level_pembelanjaan' => 'desa',
            'is_transfer' => false,
            'transfer_id' => $parentId,
            'provenance_label' => 'resmi',
            'sumber_url' => 'https://desa.example.go.id/apbdes/child',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(BelanjaAggregationService::class)->ringkasanPerLapis($surabayaId, 2026);
        $totalBelanja = array_sum(array_column($result['belanja_per_lapis'], 'total_pagu'));

        $this->assertSame(900000000.0, $totalBelanja);
        $this->assertCount(1, $result['belanja_per_lapis']);
        $this->assertSame('desa', $result['belanja_per_lapis'][0]['level_pembelanjaan']);
    }

    public function test_mv_wilayah_ringkasan_refreshes_and_tracks_has_data_and_lewat_tenggat(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $service = app(BelanjaAggregationService::class);
        $service->refreshWilayahSummary();

        $initial = DB::table('mv_wilayah_ringkasan')->where('kode_bps', '3578')->first();
        $this->assertNotNull($initial);
        $this->assertFalse((bool) $initial->has_data);
        $this->assertSame(0, (int) $initial->total_paket);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Bina Marga Kota Surabaya',
            'nama_normalized' => 'dinas bina marga kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $paket = Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-2026-001',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Saluran Drainase Rungkut',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 1250000000.00,
            'hps' => 1200000000.00,
            'nilai_kontrak' => 1180000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $surabaya->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'jadwal_mulai' => '2026-01-10',
            'jadwal_selesai' => '2026-06-30',
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/2026001',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('a', 64),
        ]);

        Temuan::create([
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Jadwal selesai kontrak telah terlampaui tanpa status selesai',
            'detail' => ['hari_terlampaui' => 14],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        $service->refreshWilayahSummary();

        $refreshed = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '3578')
            ->where('tahun', 2026)
            ->first();

        $this->assertNotNull($refreshed);
        $this->assertTrue((bool) $refreshed->has_data);
        $this->assertSame(1, (int) $refreshed->total_paket);
        $this->assertSame(1, (int) $refreshed->lewat_tenggat_count);
        $this->assertSame(1, (int) $refreshed->temuan_prioritas);
        $this->assertSame(0.0, (float) $refreshed->pct_dokumen_lengkap);

        Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'kontrak',
            'judul' => 'Dokumen Kontrak Saluran Drainase',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        // Exercise unpopulated fallback path before populated concurrent path
        DB::statement('REFRESH MATERIALIZED VIEW mv_wilayah_ringkasan WITH NO DATA');
        $service->refreshWilayahSummary();

        $withDokumen = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '3578')
            ->where('tahun', 2026)
            ->first();

        $this->assertNotNull($withDokumen);
        $this->assertSame(100.0, (float) $withDokumen->pct_dokumen_lengkap);
    }

    public function test_mv_wilayah_ringkasan_does_not_fan_out_totals_when_paket_has_multiple_temuan(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $instansi = Instansi::create([
            'nama' => 'Dinas Perhubungan Kota Surabaya',
            'nama_normalized' => 'dinas perhubungan kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $paket = Paket::create([
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-2026-FANOUT',
            'tahun' => 2026,
            'nama' => 'Pengadaan Sistem Kendali Lalu Lintas',
            'jenis' => JenisPaket::Konstruksi,
            'metode' => MetodePengadaan::Tender,
            'pagu' => 5000000000.00,
            'hps' => 4950000000.00,
            'nilai_kontrak' => 4900000000.00,
            'status' => StatusPaket::Aktif,
            'instansi_id' => $instansi->id,
            'wilayah_id' => $surabaya->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/2026999',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('e', 64),
        ]);

        Temuan::create([
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::TenggatTerlampaui,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Tenggat pelaksanaan terlampaui',
            'detail' => ['hari_terlampaui' => 10],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        Temuan::create([
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::PaguNaikPascaPengumuman,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Nilai pagu berubah setelah pengumuman',
            'detail' => ['kenaikan_pct' => 25],
            'versi_algoritma' => 'v1.0',
            'is_active' => true,
            'dihitung_pada' => now(),
        ]);

        Temuan::create([
            'paket_id' => $paket->id,
            'jenis' => JenisTemuan::KontrakMendekatiPagu,
            'tingkat' => TingkatTemuan::Prioritas,
            'judul_netral' => 'Temuan tidak aktif historis',
            'detail' => ['rasio' => 0.98],
            'versi_algoritma' => 'v1.0',
            'is_active' => false,
            'dihitung_pada' => now(),
        ]);

        app(BelanjaAggregationService::class)->refreshWilayahSummary();

        $summary = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '3578')
            ->where('tahun', 2026)
            ->first();

        $this->assertNotNull($summary);
        $this->assertSame(1, (int) $summary->total_paket);
        $this->assertSame(5000000000.0, (float) $summary->total_pagu);
        $this->assertSame(4900000000.0, (float) $summary->total_kontrak);
        $this->assertSame(2, (int) $summary->temuan_prioritas);
        $this->assertSame(1, (int) $summary->lewat_tenggat_count);
    }

    public function test_seeders_are_idempotent_and_populate_required_reference_data(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $wilayahCountFirst = DB::table('wilayah')->count();
        $sumberDanaCountFirst = DB::table('sumber_dana')->count();
        $hariLiburCountFirst = DB::table('hari_libur')->count();
        $pipelineSourceCountFirst = DB::table('pipeline_sources')->count();

        $this->seed(TestFixtureSeeder::class);

        $this->assertSame(73, $wilayahCountFirst);
        $this->assertSame($wilayahCountFirst, DB::table('wilayah')->count());
        $this->assertSame(10, $sumberDanaCountFirst);
        $this->assertSame($sumberDanaCountFirst, DB::table('sumber_dana')->count());
        $this->assertGreaterThanOrEqual(45, $hariLiburCountFirst);
        $this->assertSame($hariLiburCountFirst, DB::table('hari_libur')->count());
        $this->assertSame(
            'Hari Raya Waisak 2570 BE',
            DB::table('hari_libur')->where('tanggal', '2026-05-31')->value('keterangan')
        );
        $this->assertSame(3, $pipelineSourceCountFirst);
        $this->assertSame($pipelineSourceCountFirst, DB::table('pipeline_sources')->count());

        $surabaya = DB::table('wilayah')->where('kode_bps', '3578')->first();
        $this->assertNotNull($surabaya);
        $this->assertSame(
            31,
            DB::table('wilayah')->where('parent_id', $surabaya->id)->where('tipe', 'kecamatan')->count()
        );
        $rungkut = DB::table('wilayah')->where('kode_bps', '357803')->first();
        $this->assertNotNull($rungkut);
        $this->assertSame('Rungkut', $rungkut->nama);

        $centroid = DB::selectOne("SELECT ST_X(centroid) AS lng, ST_Y(centroid) AS lat FROM wilayah WHERE kode_bps = '3578'");
        $this->assertEqualsWithDelta(112.7521, (float) $centroid->lng, 0.0001);
        $this->assertEqualsWithDelta(-7.2575, (float) $centroid->lat, 0.0001);

        $this->assertTrue(Schema::hasIndex('wilayah', 'idx_wilayah_geom'));
        $this->assertTrue(Schema::hasIndex('harga_acuan', 'idx_harga_acuan_trgm'));

        $expectedIndexes = [
            'idx_mv_wilayah_ringkasan',
            'idx_wilayah_geom',
            'idx_wilayah_parent',
            'idx_paket_geom',
            'idx_paket_wilayah_tahun_jenis',
            'idx_paket_instansi_tahun',
            'idx_paket_tenggat_aktif',
            'idx_temuan_active',
            'idx_snapshot_paket_waktu',
            'idx_rab_item_paket',
            'idx_harga_acuan_trgm',
            'idx_laporan_paket_tampil',
            'idx_pengingat_due',
        ];

        $existingIndexes = DB::table('pg_indexes')
            ->where('schemaname', 'public')
            ->whereIn('indexname', $expectedIndexes)
            ->pluck('indexname')
            ->all();

        sort($expectedIndexes);
        sort($existingIndexes);
        $this->assertSame($expectedIndexes, $existingIndexes);
    }

    public function test_eloquent_models_enforce_fillable_public_id_enum_casts_and_relations(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $apbn = SumberDana::query()->where('kode', 'APBN')->firstOrFail();
        $source = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();

        $this->assertSame(StatusSumberPipeline::Aktif, $source->status);
        $this->assertCount(31, $surabaya->children);
        $this->assertSame('35', $surabaya->parent?->kode_bps);

        $instansi = Instansi::create([
            'nama' => 'Dinas Perumahan Rakyat',
            'nama_normalized' => 'dinas perumahan rakyat',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $program = Program::create([
            'instansi_id' => $instansi->id,
            'wilayah_id' => $surabaya->id,
            'tahun' => 2026,
            'kode' => 'PRG-01',
            'nama' => 'Program Perumahan',
            'pagu' => 500000000,
            'sumber_dana_id' => $apbn->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd',
            'diambil_pada' => now(),
        ]);

        $kegiatan = Kegiatan::create([
            'program_id' => $program->id,
            'kode' => 'KEG-01',
            'nama' => 'Bantuan Perbaikan Rumah',
            'pagu' => 500000000,
            'jenis' => JenisKegiatan::Hibah,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/keg',
            'diambil_pada' => now(),
        ]);

        PenerimaManfaat::create([
            'kegiatan_id' => $kegiatan->id,
            'nama_penerima' => 'RT 01 RW 02 Kelurahan Rungkut',
            'jenis_penerima' => 'rt',
            'jumlah_penerima' => 1,
            'nilai' => 50000000,
            'periode' => '2026-Q1',
            'wilayah_id' => $surabaya->id,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/rt',
            'diambil_pada' => now(),
        ]);

        // Verify mass-assignment cannot overwrite server-generated public_id when excluded from $fillable
        $paket = Paket::create([
            'public_id' => '00000000-0000-0000-0000-000000000000',
            'lpse_kode' => 'lpse_surabaya',
            'kode_paket' => 'PKT-MODEL-01',
            'tahun' => 2026,
            'nama' => 'Pengadaan Lampu Jalan',
            'jenis' => JenisPaket::Barang,
            'metode' => MetodePengadaan::EPurchasing,
            'status' => StatusPaket::Draft,
            'instansi_id' => $instansi->id,
            'kegiatan_id' => $kegiatan->id,
            'sumber_dana_id' => $apbn->id,
            'ppk_inisial' => 'A.R.',
            'wilayah_id' => $surabaya->id,
            'presisi_lokasi' => PresisiLokasi::Kabkota,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/999',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('b', 64),
        ]);

        $this->assertTrue(Str::isUuid((string) $paket->public_id));
        $this->assertNotSame('00000000-0000-0000-0000-000000000000', $paket->public_id);
        $this->assertNull($paket->pagu);
        $this->assertSame(StatusPaket::Draft, $paket->status);

        $penyedia = Penyedia::create([
            'nama' => 'PT Terang Nusantara',
            'nama_normalized' => 'pt terang nusantara',
            'npwp_hmac' => str_repeat('c', 64),
            'wilayah_id' => $surabaya->id,
        ]);
        $this->assertTrue(Str::isUuid((string) $penyedia->public_id));

        Peserta::create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'harga_penawaran' => 100000000,
            'menang' => true,
        ]);

        JadwalTahap::create([
            'paket_id' => $paket->id,
            'urutan' => 1,
            'tahap' => 'Pengumuman Pascakualifikasi',
            'mulai' => now(),
            'selesai' => now()->addDays(7),
        ]);

        $dokumen = Dokumen::create([
            'paket_id' => $paket->id,
            'tipe' => 'kontrak',
            'judul' => 'Kontrak Lampu Jalan',
            'status_akses' => StatusAksesDokumen::Terbuka,
            'provenance_label' => ProvenanceLabel::Resmi,
            'diambil_pada' => now(),
        ]);

        $kontrak = Kontrak::create([
            'paket_id' => $paket->id,
            'penyedia_id' => $penyedia->id,
            'nomor' => 'KTR-01/2026',
            'nilai' => 98000000,
            'sumber_dokumen_id' => $dokumen->id,
            'provenance_label' => ProvenanceLabel::Resmi,
        ]);

        Pembayaran::create([
            'kontrak_id' => $kontrak->id,
            'termin' => 'Termin 1',
            'nilai' => 49000000,
            'sumber_dokumen_id' => $dokumen->id,
            'provenance_label' => ProvenanceLabel::Resmi,
            'status_verifikasi' => 'resmi',
        ]);

        Snapshot::create([
            'paket_id' => $paket->id,
            'raw_archive_key' => 'lpse_surabaya/2026/12/02/abc.html',
            'hash_konten' => str_repeat('d', 64),
            'payload' => ['status' => 'draft'],
            'diff' => ['status' => ['old' => null, 'new' => 'draft']],
            'diambil_pada' => now(),
        ]);

        PipelineRun::create([
            'source_id' => $source->id,
            'stage' => 'fetch',
            'status' => 'success',
            'fetched_count' => 1,
            'parsed_count' => 1,
            'changed_count' => 1,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->assertCount(1, $paket->peserta);
        $this->assertCount(1, $paket->jadwalTahap);
        $this->assertCount(1, $paket->kontrak);
        $this->assertCount(1, $paket->dokumen);
        $this->assertCount(1, $paket->snapshots);
        $this->assertCount(1, $kontrak->pembayaran);
        $this->assertCount(1, $penyedia->kontrak);
        $this->assertCount(1, $program->kegiatan);
        $this->assertCount(1, $kegiatan->penerimaManfaat);

        $domainModels = [
            Wilayah::class,
            Instansi::class,
            SumberDana::class,
            Program::class,
            Kegiatan::class,
            PenerimaManfaat::class,
            Paket::class,
            Peserta::class,
            JadwalTahap::class,
            Kontrak::class,
            Pembayaran::class,
            Dokumen::class,
            Penyedia::class,
            PipelineSource::class,
            PipelineRun::class,
            Snapshot::class,
            Temuan::class,
        ];

        foreach ($domainModels as $modelClass) {
            $instance = new $modelClass;
            $this->assertNotEmpty($instance->getFillable(), "{$modelClass} must define explicit \$fillable");
            $this->assertSame(['*'], $instance->getGuarded(), "{$modelClass} must keep default guard against unguarded mass assignment");
        }
    }
}
