<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use App\Http\Requests\Api\V1\AnggaranIndexRequest;
use App\Http\Requests\Api\V1\PenerimaManfaatIndexRequest;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AnggaranAndPenerimaManfaatApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_anggaran_endpoint_returns_only_non_project_spending_and_rejects_proyek_filter(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $sidoarjo = Wilayah::query()->where('kode_bps', '3515')->firstOrFail();

        $apbdKabkota = SumberDana::query()->where('kode', 'APBD_KABKOTA')->firstOrFail();
        $apbn = SumberDana::query()->where('kode', 'APBN')->firstOrFail();

        $instansiSby = Instansi::create([
            'nama' => 'Badan Pengelolaan Keuangan dan Aset Daerah Kota Surabaya',
            'nama_normalized' => 'badan pengelolaan keuangan dan aset daerah kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $instansiRungkut = Instansi::create([
            'nama' => 'Kecamatan Rungkut Kota Surabaya',
            'nama_normalized' => 'kecamatan rungkut kota surabaya',
            'tipe' => 'kecamatan',
            'wilayah_id' => $rungkut->id,
        ]);

        $instansiSda = Instansi::create([
            'nama' => 'BPKAD Kabupaten Sidoarjo',
            'nama_normalized' => 'bpkad kabupaten sidoarjo',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $sidoarjo->id,
        ]);

        $programSby = Program::create([
            'instansi_id' => $instansiSby->id,
            'wilayah_id' => $surabaya->id,
            'tahun' => 2026,
            'kode' => 'PRG-SBY-ANG-2026',
            'nama' => 'Program Penunjang Urusan Pemerintahan Daerah',
            'pagu' => 5000000000.00,
            'sumber_dana_id' => $apbdKabkota->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/prg-ang',
            'diambil_pada' => now(),
        ]);

        $programSby2025 = Program::create([
            'instansi_id' => $instansiSby->id,
            'wilayah_id' => $surabaya->id,
            'tahun' => 2025,
            'kode' => 'PRG-SBY-ANG-2025',
            'nama' => 'Program Penunjang 2025',
            'pagu' => 1000000000.00,
            'sumber_dana_id' => $apbdKabkota->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2025/prg-ang',
            'diambil_pada' => now(),
        ]);

        $programSda = Program::create([
            'instansi_id' => $instansiSda->id,
            'wilayah_id' => $sidoarjo->id,
            'tahun' => 2026,
            'kode' => 'PRG-SDA-ANG-2026',
            'nama' => 'Program Penunjang Sidoarjo',
            'pagu' => 1500000000.00,
            'sumber_dana_id' => $apbn->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://sidoarjokab.go.id/apbd/2026/prg-ang',
            'diambil_pada' => now(),
        ]);

        // Seed 1 proyek, 1 hibah, 1 gaji, 1 operasional under Surabaya (3578) in 2026
        Kegiatan::create([
            'program_id' => $programSby->id,
            'kode' => 'KEG-PROYEK-01',
            'nama' => 'Pembangunan Saluran Drainase Surabaya',
            'pagu' => 2000000000.00,
            'realisasi' => 1500000000.00,
            'jenis' => JenisKegiatan::Proyek,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/keg-proyek',
            'diambil_pada' => now(),
        ]);

        Kegiatan::create([
            'program_id' => $programSby->id,
            'kode' => 'KEG-HIBAH-01',
            'nama' => 'Hibah Operasional RT/RW Surabaya',
            'pagu' => 750000000.00,
            'realisasi' => 700000000.00,
            'jenis' => JenisKegiatan::Hibah,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/keg-hibah',
            'diambil_pada' => now(),
        ]);

        Kegiatan::create([
            'program_id' => $programSby->id,
            'kode' => 'KEG-GAJI-01',
            'nama' => 'Penyediaan Gaji dan Tunjangan ASN',
            'pagu' => 1200000000.00,
            'realisasi' => null,
            'jenis' => JenisKegiatan::Gaji,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/keg-gaji',
            'diambil_pada' => now(),
        ]);

        Kegiatan::create([
            'program_id' => $programSby->id,
            'kode' => 'KEG-OPS-01',
            'nama' => 'Penyediaan Jasa Pelayanan Umum Kantor',
            'pagu' => 450000000.00,
            'realisasi' => null,
            'jenis' => JenisKegiatan::Operasional,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/keg-ops',
            'diambil_pada' => now(),
        ]);

        // Excluded by year (2025) and excluded by wilayah (Sidoarjo)
        Kegiatan::create([
            'program_id' => $programSby2025->id,
            'kode' => 'KEG-OPS-2025',
            'nama' => 'Operasional Kantor 2025',
            'pagu' => 250000000.00,
            'realisasi' => 240000000.00,
            'jenis' => JenisKegiatan::Operasional,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2025/keg-ops',
            'diambil_pada' => now(),
        ]);

        Kegiatan::create([
            'program_id' => $programSda->id,
            'kode' => 'KEG-PERJ-SDA',
            'nama' => 'Perjalanan Dinas Luar Daerah Sidoarjo',
            'pagu' => 180000000.00,
            'realisasi' => 150000000.00,
            'jenis' => JenisKegiatan::Perjalanan,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://sidoarjokab.go.id/apbd/2026/keg-perj',
            'diambil_pada' => now(),
        ]);

        $response = $this->getJson('/api/v1/anggaran?wilayah=3578&tahun=2026');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kode', 'KEG-GAJI-01')
            ->assertJsonPath('data.0.jenis', 'gaji')
            ->assertJsonPath('data.0.pagu', '1200000000.00')
            ->assertJsonPath('data.0.realisasi', null)
            ->assertJsonPath('data.0.program.kode', 'PRG-SBY-ANG-2026')
            ->assertJsonPath('data.0.program.tahun', 2026)
            ->assertJsonPath('data.0.program.level_pembelanjaan', 'kabkota')
            ->assertJsonPath('data.0.program.sumber_dana.kode', 'APBD_KABKOTA')
            ->assertJsonPath('data.0.instansi.id', $instansiSby->id)
            ->assertJsonPath('data.0.instansi.nama', $instansiSby->nama)
            ->assertJsonPath('data.0.instansi.tipe', 'opd_kabkota')
            ->assertJsonPath('data.0.wilayah.kode_bps', '3578')
            ->assertJsonPath('data.1.kode', 'KEG-OPS-01')
            ->assertJsonPath('data.1.jenis', 'operasional')
            ->assertJsonPath('data.1.realisasi', null)
            ->assertJsonPath('meta.pagination.page', 1)
            ->assertJsonPath('meta.pagination.per_page', 20)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.ringkasan.total_kegiatan', 2)
            ->assertJsonPath('meta.ringkasan.total_pagu', '1650000000.00')
            ->assertJsonPath('meta.ringkasan.total_realisasi', null)
            ->assertJsonPath('meta.ringkasan.per_jenis.gaji.total_kegiatan', 1)
            ->assertJsonPath('meta.ringkasan.per_jenis.gaji.total_pagu', '1200000000.00')
            ->assertJsonPath('meta.ringkasan.per_jenis.gaji.total_realisasi', null)
            ->assertJsonPath('meta.ringkasan.per_jenis.operasional.total_kegiatan', 1)
            ->assertJsonPath('meta.ringkasan.per_jenis.operasional.total_pagu', '450000000.00')
            ->assertJsonPath('meta.ringkasan.per_jenis.operasional.total_realisasi', null)
            ->assertJsonPath('meta.ringkasan.per_jenis.perjalanan.total_kegiatan', 0)
            ->assertJsonPath('meta.ringkasan.per_jenis.perjalanan.total_pagu', '0.00')
            ->assertJsonPath('meta.ringkasan.per_jenis.perjalanan.total_realisasi', null)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'kode',
                        'nama',
                        'jenis',
                        'pagu',
                        'realisasi',
                        'program' => [
                            'kode',
                            'nama',
                            'tahun',
                            'level_pembelanjaan',
                            'sumber_dana' => ['kode', 'nama'],
                        ],
                        'instansi' => ['id', 'nama', 'tipe'],
                        'wilayah' => ['kode_bps', 'nama', 'tipe'],
                        'provenance' => ['label', 'sumber_url', 'diambil_pada'],
                    ],
                ],
                'meta' => [
                    'pagination' => ['page', 'per_page', 'total', 'last_page'],
                    'ringkasan' => [
                        'total_kegiatan',
                        'total_pagu',
                        'total_realisasi',
                        'per_jenis' => [
                            'operasional' => ['total_kegiatan', 'total_pagu', 'total_realisasi'],
                            'gaji' => ['total_kegiatan', 'total_pagu', 'total_realisasi'],
                            'perjalanan' => ['total_kegiatan', 'total_pagu', 'total_realisasi'],
                        ],
                    ],
                    'filters_applied',
                ],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        // Sequential integer IDs must not leak on rows, program, or wilayah
        $this->assertArrayNotHasKey('id', $response->json('data.0'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.program'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.wilayah'));

        // Ensure no leaked project/hibah/bansos types anywhere in data or per_jenis
        $returnedTypes = array_column($response->json('data'), 'jenis');
        $this->assertNotContains('proyek', $returnedTypes);
        $this->assertNotContains('hibah', $returnedTypes);
        $this->assertNotContains('bansos', $returnedTypes);
        $this->assertArrayNotHasKey('proyek', $response->json('meta.ringkasan.per_jenis'));
        $this->assertArrayNotHasKey('hibah', $response->json('meta.ringkasan.per_jenis'));
        $this->assertArrayNotHasKey('bansos', $response->json('meta.ringkasan.per_jenis'));

        // Recursive wilayah filter via instansi fallback when program.wilayah_id is null
        $programRungkut = Program::create([
            'instansi_id' => $instansiRungkut->id,
            'wilayah_id' => null,
            'tahun' => 2026,
            'kode' => 'PRG-RNG-PERJ-2026',
            'nama' => 'Program Perjalanan Dinas Rungkut',
            'pagu' => 150000000.00,
            'sumber_dana_id' => $apbdKabkota->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kecamatan,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://rungkut.surabaya.go.id/apbd/2026',
            'diambil_pada' => now(),
        ]);

        Kegiatan::create([
            'program_id' => $programRungkut->id,
            'kode' => 'KEG-PERJ-RNG',
            'nama' => 'Perjalanan Dinas Dalam Kota Rungkut',
            'pagu' => 100000000.00,
            'realisasi' => 75000000.00,
            'jenis' => JenisKegiatan::Perjalanan,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://rungkut.surabaya.go.id/apbd/2026/keg-perj',
            'diambil_pada' => now(),
        ]);

        $this->getJson('/api/v1/anggaran?wilayah=3578&tahun=2026')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.wilayah.kode_bps', '357803')
            ->assertJsonPath('meta.ringkasan.total_kegiatan', 3)
            ->assertJsonPath('meta.ringkasan.total_pagu', '1750000000.00')
            ->assertJsonPath('meta.ringkasan.total_realisasi', '75000000.00')
            ->assertJsonPath('meta.ringkasan.per_jenis.perjalanan.total_kegiatan', 1)
            ->assertJsonPath('meta.ringkasan.per_jenis.perjalanan.total_realisasi', '75000000.00');

        // Pagination slices data while ringkasan keeps full filtered totals
        $this->getJson('/api/v1/anggaran?wilayah=3578&tahun=2026&per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kode', 'KEG-OPS-01')
            ->assertJsonPath('meta.pagination.page', 2)
            ->assertJsonPath('meta.pagination.per_page', 1)
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonPath('meta.pagination.last_page', 3)
            ->assertJsonPath('meta.ringkasan.total_kegiatan', 3)
            ->assertJsonPath('meta.ringkasan.total_pagu', '1750000000.00');

        // Filter by jenis, instansi_id, dana
        $this->getJson('/api/v1/anggaran?wilayah=3578&tahun=2026&jenis=perjalanan&instansi_id='.$instansiRungkut->id.'&dana=apbd_kabkota')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kode', 'KEG-PERJ-RNG')
            ->assertJsonPath('data.0.realisasi', '75000000.00');

        // Defense-in-depth: direct service call cannot return proyek even if passed manually
        $directProyekResult = app(AnggaranQueryService::class)->paginateAnggaran([
            'wilayah' => '3578',
            'tahun' => 2026,
            'jenis' => 'proyek',
        ]);
        $this->assertSame(0, $directProyekResult['paginator']->total());

        // Unknown wilayah returns empty 200
        $this->getJson('/api/v1/anggaran?wilayah=9999&tahun=2026')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.ringkasan.total_kegiatan', 0)
            ->assertJsonPath('meta.ringkasan.total_pagu', '0.00')
            ->assertJsonPath('meta.ringkasan.total_realisasi', null);

        // Strictly reject non-anggaran jenis & invalid params with HTTP 422
        $this->getJson('/api/v1/anggaran?jenis=proyek')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?jenis=hibah')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?jenis=bansos')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?wilayah=abc')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?wilayah=12345678901')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?tahun=1999')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?instansi_id=0')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?dana=BAD!CODE')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?page=100001')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/anggaran?per_page=51')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Verify \z anchor rejects trailing newline directly in FormRequest rules
        $this->assertTrue(
            Validator::make(['wilayah' => "3578\n"], (new AnggaranIndexRequest)->rules())->fails()
        );
    }

    public function test_penerima_manfaat_endpoint_returns_rt_rw_and_hibah_only_with_recursive_wilayah(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $rungkut = Wilayah::query()->where('kode_bps', '357803')->firstOrFail();
        $tegalsari = Wilayah::query()->where('kode_bps', '357805')->firstOrFail();
        $sidoarjo = Wilayah::query()->where('kode_bps', '3515')->firstOrFail();

        $hibahRtRw = SumberDana::query()->where('kode', 'HIBAH_RTRW')->firstOrFail();
        $apbdKabkota = SumberDana::query()->where('kode', 'APBD_KABKOTA')->firstOrFail();

        $instansiRungkut = Instansi::create([
            'nama' => 'Kecamatan Rungkut Kota Surabaya',
            'nama_normalized' => 'kecamatan rungkut kota surabaya',
            'tipe' => 'kecamatan',
            'wilayah_id' => $rungkut->id,
        ]);

        $instansiDinsos = Instansi::create([
            'nama' => 'Dinas Sosial Kota Surabaya',
            'nama_normalized' => 'dinas sosial kota surabaya',
            'tipe' => 'opd_kabkota',
            'wilayah_id' => $surabaya->id,
        ]);

        $programRtRw = Program::create([
            'instansi_id' => $instansiRungkut->id,
            'wilayah_id' => $rungkut->id,
            'tahun' => 2026,
            'kode' => 'PRG-RTRW-2026',
            'nama' => 'Program Pemberdayaan Masyarakat Kelurahan',
            'pagu' => 500000000.00,
            'sumber_dana_id' => $hibahRtRw->id,
            'level_pembelanjaan' => LevelPembelanjaan::RtRw,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/rtrw',
            'diambil_pada' => now(),
        ]);

        $programBansos = Program::create([
            'instansi_id' => $instansiDinsos->id,
            'wilayah_id' => $surabaya->id,
            'tahun' => 2026,
            'kode' => 'PRG-BANSOS-2026',
            'nama' => 'Program Perlindungan dan Jaminan Sosial',
            'pagu' => 900000000.00,
            'sumber_dana_id' => $apbdKabkota->id,
            'level_pembelanjaan' => LevelPembelanjaan::Kabkota,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://dinsos.surabaya.go.id/bansos/2026',
            'diambil_pada' => now(),
        ]);

        $programRtRw2025 = Program::create([
            'instansi_id' => $instansiRungkut->id,
            'wilayah_id' => $rungkut->id,
            'tahun' => 2025,
            'kode' => 'PRG-RTRW-2025',
            'nama' => 'Program Pemberdayaan 2025',
            'pagu' => 200000000.00,
            'sumber_dana_id' => $hibahRtRw->id,
            'level_pembelanjaan' => LevelPembelanjaan::RtRw,
            'is_transfer' => false,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2025/rtrw',
            'diambil_pada' => now(),
        ]);

        $kegiatanHibah = Kegiatan::create([
            'program_id' => $programRtRw->id,
            'kode' => 'KEG-HIBAH-RT-01',
            'nama' => 'Bantuan Operasional RT/RW Kecamatan Rungkut',
            'pagu' => 120000000.00,
            'jenis' => JenisKegiatan::Hibah,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/hibah-rt',
            'diambil_pada' => now(),
        ]);

        $kegiatanBansos = Kegiatan::create([
            'program_id' => $programBansos->id,
            'kode' => 'KEG-BANSOS-01',
            'nama' => 'Bantuan Sosial Pangan Keluarga Pra-Sejahtera',
            'pagu' => 300000000.00,
            'jenis' => JenisKegiatan::Bansos,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://dinsos.surabaya.go.id/bansos/2026/keg-01',
            'diambil_pada' => now(),
        ]);

        $kegiatanHibah2025 = Kegiatan::create([
            'program_id' => $programRtRw2025->id,
            'kode' => 'KEG-HIBAH-2025',
            'nama' => 'Bantuan Operasional RT 2025',
            'pagu' => 50000000.00,
            'jenis' => JenisKegiatan::Hibah,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2025/hibah-rt',
            'diambil_pada' => now(),
        ]);

        // Rogue / malformed links to non-hibah/non-bansos kegiatan that MUST NEVER leak
        $kegiatanProyekRogue = Kegiatan::create([
            'program_id' => $programBansos->id,
            'kode' => 'KEG-PROYEK-ROGUE',
            'nama' => 'Proyek Drainase Salah Taut',
            'pagu' => 400000000.00,
            'jenis' => JenisKegiatan::Proyek,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/proyek-rogue',
            'diambil_pada' => now(),
        ]);

        $kegiatanOperasionalRogue = Kegiatan::create([
            'program_id' => $programBansos->id,
            'kode' => 'KEG-OPS-ROGUE',
            'nama' => 'Operasional Kantor Salah Taut',
            'pagu' => 100000000.00,
            'jenis' => JenisKegiatan::Operasional,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/ops-rogue',
            'diambil_pada' => now(),
        ]);

        // Valid RT 05 row in Rungkut (357803)
        PenerimaManfaat::create([
            'kegiatan_id' => $kegiatanHibah->id,
            'nama_penerima' => 'RT 05 / RW 02 Kel. Rungkut Kidul',
            'jenis_penerima' => 'rt',
            'jumlah_penerima' => 1,
            'nilai' => 18000000.00,
            'periode' => '2026-Q1',
            'wilayah_id' => $rungkut->id,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2026/rt05',
            'diambil_pada' => now(),
        ]);

        // Valid bansos row in Tegalsari (357805)
        PenerimaManfaat::create([
            'kegiatan_id' => $kegiatanBansos->id,
            'nama_penerima' => 'KPM Kelurahan Kedungdoro (Anonim)',
            'jenis_penerima' => 'individu_anonim',
            'jumlah_penerima' => 45,
            'nilai' => 27000000.00,
            'periode' => '2026-Q1',
            'wilayah_id' => $tegalsari->id,
            'provenance_label' => ProvenanceLabel::Portal,
            'sumber_url' => 'https://dinsos.surabaya.go.id/bansos/2026/kedungdoro',
            'diambil_pada' => now(),
        ]);

        // Excluded by year (2025) and excluded by wilayah (Sidoarjo)
        PenerimaManfaat::create([
            'kegiatan_id' => $kegiatanHibah2025->id,
            'nama_penerima' => 'RT 01 Kel. Rungkut Kidul 2025',
            'jenis_penerima' => 'rt',
            'jumlah_penerima' => 1,
            'nilai' => 15000000.00,
            'periode' => '2025-Q1',
            'wilayah_id' => $rungkut->id,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://surabaya.go.id/apbd/2025/rt01',
            'diambil_pada' => now(),
        ]);

        PenerimaManfaat::create([
            'kegiatan_id' => $kegiatanHibah->id,
            'nama_penerima' => 'RT 03 Sidoarjo',
            'jenis_penerima' => 'rt',
            'jumlah_penerima' => 1,
            'nilai' => 12000000.00,
            'periode' => '2026-Q1',
            'wilayah_id' => $sidoarjo->id,
            'provenance_label' => ProvenanceLabel::Resmi,
            'sumber_url' => 'https://sidoarjokab.go.id/apbd/2026/rt03',
            'diambil_pada' => now(),
        ]);

        // Rogue rows in Rungkut pointing to proyek and operasional kegiatan (bypassing app checks via DB)
        DB::table('penerima_manfaat')->insert([
            [
                'kegiatan_id' => $kegiatanProyekRogue->id,
                'nama_penerima' => 'Penerima Rogue Proyek',
                'jenis_penerima' => 'lembaga',
                'jumlah_penerima' => 5,
                'nilai' => 99000000.00,
                'periode' => '2026-Q1',
                'wilayah_id' => $rungkut->id,
                'provenance_label' => 'resmi',
                'sumber_url' => 'https://surabaya.go.id/rogue-proyek',
                'diambil_pada' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'kegiatan_id' => $kegiatanOperasionalRogue->id,
                'nama_penerima' => 'Penerima Rogue Operasional',
                'jenis_penerima' => 'kelompok',
                'jumlah_penerima' => 3,
                'nilai' => 88000000.00,
                'periode' => '2026-Q1',
                'wilayah_id' => $rungkut->id,
                'provenance_label' => 'resmi',
                'sumber_url' => 'https://surabaya.go.id/rogue-ops',
                'diambil_pada' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->getJson('/api/v1/penerima-manfaat?wilayah=3578&tahun=2026');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.page', 1)
            ->assertJsonPath('meta.pagination.per_page', 20)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.ringkasan.total_penerima_rows', 2)
            ->assertJsonPath('meta.ringkasan.total_jumlah_penerima', 46)
            ->assertJsonPath('meta.ringkasan.total_nilai', '45000000.00')
            ->assertJsonPath(
                'meta.ringkasan.catatan_moda',
                'Bantuan operasional RT/RW, hibah, dan bansos ditampilkan di Moda Penerima Manfaat, bukan di peta proyek.'
            )
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'nama_penerima',
                        'jenis_penerima',
                        'jumlah_penerima',
                        'nilai',
                        'periode',
                        'wilayah' => ['kode_bps', 'nama', 'tipe'],
                        'kegiatan' => ['kode', 'nama', 'jenis'],
                        'program' => [
                            'kode',
                            'nama',
                            'tahun',
                            'level_pembelanjaan',
                            'sumber_dana' => ['kode', 'nama'],
                        ],
                        'instansi' => ['nama'],
                        'provenance' => ['label', 'sumber_url', 'diambil_pada'],
                    ],
                ],
                'meta' => [
                    'pagination' => ['page', 'per_page', 'total', 'last_page'],
                    'ringkasan' => [
                        'total_penerima_rows',
                        'total_jumlah_penerima',
                        'total_nilai',
                        'catatan_moda',
                    ],
                    'filters_applied',
                ],
                'provenance' => ['label', 'sumber_url', 'diambil_pada', 'metodologi_url'],
            ]);

        $names = array_column($response->json('data'), 'nama_penerima');
        $this->assertContains('RT 05 / RW 02 Kel. Rungkut Kidul', $names);
        $this->assertContains('KPM Kelurahan Kedungdoro (Anonim)', $names);
        $this->assertNotContains('Penerima Rogue Proyek', $names);
        $this->assertNotContains('Penerima Rogue Operasional', $names);

        // Zero sequential integer ID exposure on beneficiary rows
        $this->assertArrayNotHasKey('id', $response->json('data.0'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.wilayah'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.kegiatan'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.program'));
        $this->assertArrayNotHasKey('id', $response->json('data.0.instansi'));

        // Pagination slices data while ringkasan keeps full filtered totals
        $this->getJson('/api/v1/penerima-manfaat?wilayah=3578&tahun=2026&per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_penerima', 'RT 05 / RW 02 Kel. Rungkut Kidul')
            ->assertJsonPath('meta.pagination.page', 2)
            ->assertJsonPath('meta.pagination.per_page', 1)
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonPath('meta.ringkasan.total_penerima_rows', 2)
            ->assertJsonPath('meta.ringkasan.total_jumlah_penerima', 46)
            ->assertJsonPath('meta.ringkasan.total_nilai', '45000000.00');

        // Filter by jenis_penerima & periode returns exact RT 05 row
        $this->getJson('/api/v1/penerima-manfaat?wilayah=3578&tahun=2026&jenis_penerima=rt&periode=2026-Q1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_penerima', 'RT 05 / RW 02 Kel. Rungkut Kidul')
            ->assertJsonPath('data.0.jenis_penerima', 'rt')
            ->assertJsonPath('data.0.jumlah_penerima', 1)
            ->assertJsonPath('data.0.nilai', '18000000.00')
            ->assertJsonPath('data.0.periode', '2026-Q1')
            ->assertJsonPath('data.0.wilayah.kode_bps', '357803')
            ->assertJsonPath('data.0.kegiatan.kode', 'KEG-HIBAH-RT-01')
            ->assertJsonPath('data.0.kegiatan.jenis', 'hibah')
            ->assertJsonPath('data.0.program.level_pembelanjaan', 'rt_rw')
            ->assertJsonPath('data.0.program.sumber_dana.kode', 'HIBAH_RTRW')
            ->assertJsonPath('data.0.instansi.nama', 'Kecamatan Rungkut Kota Surabaya')
            ->assertJsonPath('data.0.provenance.label', 'resmi')
            ->assertJsonPath('meta.ringkasan.total_penerima_rows', 1)
            ->assertJsonPath('meta.ringkasan.total_jumlah_penerima', 1)
            ->assertJsonPath('meta.ringkasan.total_nilai', '18000000.00');

        // Unknown wilayah returns empty 200 with zeroed ringkasan & catatan_moda
        $this->getJson('/api/v1/penerima-manfaat?wilayah=9999&tahun=2026')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.ringkasan.total_penerima_rows', 0)
            ->assertJsonPath('meta.ringkasan.total_jumlah_penerima', 0)
            ->assertJsonPath('meta.ringkasan.total_nilai', '0.00')
            ->assertJsonPath(
                'meta.ringkasan.catatan_moda',
                'Bantuan operasional RT/RW, hibah, dan bansos ditampilkan di Moda Penerima Manfaat, bukan di peta proyek.'
            );

        // Reject invalid parameters with HTTP 422
        $this->getJson('/api/v1/penerima-manfaat?jenis_penerima=invalid')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?wilayah=abc')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?wilayah=12345678901')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?tahun=1999')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?periode='.str_repeat('a', 31))->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?periode=2026%00Q1')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?periode=2026%0AQ1')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?page=100001')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/penerima-manfaat?per_page=51')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Verify \z anchor rejects trailing newline directly in FormRequest rules
        $this->assertTrue(
            Validator::make(['wilayah' => "3578\n"], (new PenerimaManfaatIndexRequest)->rules())->fails()
        );
    }

    public function test_unfiltered_requests_serialize_empty_filters_applied_as_json_object(): void
    {
        $this->seed(TestFixtureSeeder::class);

        $anggaranResponse = $this->getJson('/api/v1/anggaran')->assertOk();
        $anggaranDecoded = json_decode((string) $anggaranResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $anggaranDecoded->meta->filters_applied);
        $this->assertStringContainsString('"filters_applied":{}', (string) $anggaranResponse->getContent());

        $penerimaResponse = $this->getJson('/api/v1/penerima-manfaat')->assertOk();
        $penerimaDecoded = json_decode((string) $penerimaResponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $penerimaDecoded->meta->filters_applied);
        $this->assertStringContainsString('"filters_applied":{}', (string) $penerimaResponse->getContent());
    }

    public function test_routes_attach_api_read_rate_limiter_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn ($route) => $route->uri());

        $anggaranRoute = $routes->get('api/v1/anggaran');
        $penerimaRoute = $routes->get('api/v1/penerima-manfaat');

        $this->assertNotNull($anggaranRoute);
        $this->assertNotNull($penerimaRoute);
        $this->assertContains('throttle:api-read', $anggaranRoute->gatherMiddleware());
        $this->assertContains('throttle:api-read', $penerimaRoute->gatherMiddleware());
    }
}
