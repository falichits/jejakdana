<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusModerasi;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\StatusPpid;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use App\Domain\Shared\Enums\TingkatTemuan;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseSchemaContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_domain_tables_exist(): void
    {
        $expected = [
            'wilayah', 'instansi', 'sumber_dana', 'program', 'kegiatan', 'penerima_manfaat',
            'paket', 'penyedia', 'peserta', 'jadwal_tahap', 'dokumen', 'kontrak', 'pembayaran',
            'rab_item', 'harga_acuan', 'rab_perbandingan', 'snapshot', 'temuan',
            'pipeline_sources', 'pipeline_runs', 'permintaan_informasi', 'hari_libur',
            'laporan_warga', 'tanggapan_resmi', 'langganan', 'pengingat', 'audit_log',
        ];

        foreach ($expected as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} tidak ditemukan");
        }
    }

    public function test_paket_rejects_invalid_status_with_query_exception(): void
    {
        $instansiId = $this->createInstansi();

        $this->expectException(QueryException::class);

        DB::table('paket')->insert([
            'lpse_kode' => 'surabaya',
            'kode_paket' => '99999',
            'tahun' => 2026,
            'nama' => 'Paket Uji Status',
            'jenis' => 'konstruksi',
            'metode' => 'tender',
            'status' => 'korup_invalid',
            'instansi_id' => $instansiId,
            'presisi_lokasi' => 'kabkota',
            'provenance_label' => 'portal',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/99999',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_paket_rejects_missing_sumber_url_with_query_exception(): void
    {
        $instansiId = $this->createInstansi();

        $this->expectException(QueryException::class);

        DB::table('paket')->insert([
            'lpse_kode' => 'surabaya',
            'kode_paket' => '99998',
            'tahun' => 2026,
            'nama' => 'Paket Uji Provenance',
            'jenis' => 'konstruksi',
            'metode' => 'tender',
            'status' => 'aktif',
            'instansi_id' => $instansiId,
            'presisi_lokasi' => 'kabkota',
            'provenance_label' => 'portal',
            'sumber_url' => null,
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('b', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgis_point_column_accepts_wgs84_geometry(): void
    {
        DB::statement(
            "INSERT INTO wilayah (kode_bps, nama, tipe, centroid, created_at, updated_at)
             VALUES ('3578', 'Kota Surabaya', 'kabupaten', ST_SetSRID(ST_MakePoint(112.7521, -7.2575), 4326), NOW(), NOW())"
        );

        $row = DB::selectOne("SELECT ST_X(centroid) AS lng, ST_Y(centroid) AS lat FROM wilayah WHERE kode_bps = '3578'");

        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(112.7521, (float) $row->lng, 0.0001);
        $this->assertEqualsWithDelta(-7.2575, (float) $row->lat, 0.0001);
    }

    public function test_paket_and_penyedia_enforce_privacy_and_nullable_money_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('paket', [
            'public_id',
            'sumber_dana_id',
            'ppk_inisial',
            'pagu',
            'hps',
            'nilai_kontrak',
            'sumber_url',
        ]));
        $this->assertFalse(Schema::hasColumn('paket', 'ppk'));

        $this->assertTrue(Schema::hasColumns('penyedia', [
            'public_id',
            'npwp_hmac',
        ]));
        $this->assertFalse(Schema::hasColumn('penyedia', 'npwp'));

        $instansiId = $this->createInstansi();

        $paketId = DB::table('paket')->insertGetId([
            'lpse_kode' => 'surabaya',
            'kode_paket' => '10001',
            'tahun' => 2026,
            'nama' => 'Paket Tanpa Nilai Awal',
            'jenis' => 'barang',
            'metode' => 'e_purchasing',
            'pagu' => null,
            'hps' => null,
            'nilai_kontrak' => null,
            'status' => 'draft',
            'instansi_id' => $instansiId,
            'sumber_dana_id' => null,
            'ppk_inisial' => 'B.S.',
            'presisi_lokasi' => 'tidak_diketahui',
            'provenance_label' => 'portal',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10001',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('c', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $paket = DB::table('paket')->where('id', $paketId)->first();
        $this->assertNotNull($paket);
        $this->assertTrue(Str::isUuid((string) $paket->public_id));
        $this->assertNull($paket->pagu);
        $this->assertNull($paket->hps);
        $this->assertNull($paket->nilai_kontrak);
        $this->assertNull($paket->sumber_dana_id);
        $this->assertSame('B.S.', $paket->ppk_inisial);
    }

    public function test_all_domain_enums_expose_expected_string_values(): void
    {
        $this->assertSame(
            ['resmi', 'portal', 'permohonan', 'warga', 'sistem', 'belum_tersedia'],
            ProvenanceLabel::values()
        );
        $this->assertSame(
            ['pusat', 'provinsi', 'kabkota', 'kecamatan', 'desa', 'rt_rw'],
            LevelPembelanjaan::values()
        );
        $this->assertSame(
            ['proyek', 'operasional', 'hibah', 'bansos', 'gaji', 'perjalanan'],
            JenisKegiatan::values()
        );
        $this->assertSame(
            ['barang', 'konstruksi', 'jasa_konsultansi', 'jasa_lainnya'],
            JenisPaket::values()
        );
        $this->assertSame(
            ['tender', 'tender_cepat', 'seleksi', 'penunjukan_langsung', 'pengadaan_langsung', 'swakelola', 'e_purchasing'],
            MetodePengadaan::values()
        );
        $this->assertSame(
            ['draft', 'aktif', 'selesai', 'gagal', 'dibatalkan'],
            StatusPaket::values()
        );
        $this->assertSame(
            ['koordinat', 'desa', 'kecamatan', 'kabkota', 'provinsi', 'tidak_diketahui'],
            PresisiLokasi::values()
        );
        $this->assertSame(
            ['terbuka', 'perlu_permohonan', 'tidak_tersedia', 'gagal'],
            StatusAksesDokumen::values()
        );
        $this->assertSame(
            [
                'tenggat_terlampaui',
                'kontrak_mendekati_pagu',
                'harga_di_atas_acuan',
                'penyedia_berulang',
                'penunjukan_langsung_tinggi',
                'addendum_perpanjangan',
                'pagu_naik_pasca_pengumuman',
                'dokumen_tidak_tersedia',
                'belanja_tanpa_paket',
                'penyedia_baru_menang_besar',
            ],
            JenisTemuan::values()
        );
        $this->assertSame(
            ['info', 'perhatian', 'prioritas'],
            TingkatTemuan::values()
        );
        $this->assertSame(
            ['aktif', 'diblokir_bot', 'robots_disallow', 'error_sementara', 'manual_csv'],
            StatusSumberPipeline::values()
        );
        $this->assertSame(
            ['menunggu', 'tampil', 'tersembunyi', 'ditolak'],
            StatusModerasi::values()
        );
        $this->assertSame(
            ['draft', 'terkirim', 'dijawab', 'terlambat', 'keberatan', 'sengketa'],
            StatusPpid::values()
        );
    }

    public function test_deferred_document_foreign_keys_and_postgres_array_column_work(): void
    {
        $instansiId = $this->createInstansi();

        $paketId = DB::table('paket')->insertGetId([
            'lpse_kode' => 'surabaya',
            'kode_paket' => '10002',
            'tahun' => 2026,
            'nama' => 'Paket Kontrak dan Snapshot',
            'jenis' => 'konstruksi',
            'metode' => 'tender',
            'status' => 'aktif',
            'instansi_id' => $instansiId,
            'presisi_lokasi' => 'kabkota',
            'provenance_label' => 'portal',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10002',
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('d', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $penyediaId = DB::table('penyedia')->insertGetId([
            'nama' => 'CV Karya Uji',
            'nama_normalized' => 'cv karya uji',
            'npwp_hmac' => str_repeat('e', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dokumenId = DB::table('dokumen')->insertGetId([
            'paket_id' => $paketId,
            'tipe' => 'kontrak',
            'judul' => 'Dokumen Kontrak 10002',
            'status_akses' => 'terbuka',
            'provenance_label' => 'resmi',
            'diambil_pada' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $kontrakId = DB::table('kontrak')->insertGetId([
            'paket_id' => $paketId,
            'penyedia_id' => $penyediaId,
            'nilai' => 150000000.00,
            'sumber_dokumen_id' => $dokumenId,
            'provenance_label' => 'resmi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pembayaranId = DB::table('pembayaran')->insertGetId([
            'kontrak_id' => $kontrakId,
            'termin' => 'Termin 1',
            'nilai' => 50000000.00,
            'sumber_dokumen_id' => $dokumenId,
            'provenance_label' => 'resmi',
            'status_verifikasi' => 'resmi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::statement(
            "INSERT INTO snapshot (paket_id, raw_archive_key, hash_konten, payload, changed_fields, diambil_pada)
             VALUES (?, 'archives/10002.html', ?, '{\"pagu\": 150000000}'::jsonb, ARRAY['pagu', 'status']::text[], NOW())",
            [$paketId, str_repeat('f', 64)]
        );

        $snapshot = DB::selectOne('SELECT changed_fields FROM snapshot WHERE paket_id = ?', [$paketId]);
        $this->assertSame('{pagu,status}', $snapshot->changed_fields);
        $this->assertSame($dokumenId, DB::table('kontrak')->where('id', $kontrakId)->value('sumber_dokumen_id'));
        $this->assertSame($dokumenId, DB::table('pembayaran')->where('id', $pembayaranId)->value('sumber_dokumen_id'));
    }

    private function createInstansi(): int
    {
        return DB::table('instansi')->insertGetId([
            'nama' => 'Dinas Pekerjaan Umum Surabaya',
            'nama_normalized' => 'dinas pekerjaan umum surabaya',
            'tipe' => 'opd_kabkota',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
