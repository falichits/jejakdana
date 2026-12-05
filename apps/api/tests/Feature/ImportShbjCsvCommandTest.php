<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Wilayah\Models\Wilayah;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportShbjCsvCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_verified_shbj_rows_with_provenance_and_is_idempotent(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);
        $surabaya = Wilayah::query()->where('kode_bps', '3578')->firstOrFail();
        $csvPath = storage_path('app/shbj-import-test.csv');
        File::put($csvPath, implode("\n", [
            'kode,uraian,satuan,harga',
            'SHBJ-001,Beton mutu K-250,m3,"Rp 1.234.567.890,50"',
            ',Aspal beton hotmix,ton,"Rp 950.000,00"',
        ])."\n");

        try {
            $options = [
                '--wilayah' => '3578',
                '--tahun' => '2026',
                '--source-url' => 'https://surabaya.go.id/shbj/2026',
                '--file' => $csvPath,
            ];
            $this->artisan('jejakdana:import-shbj', $options)->assertExitCode(0);
            $this->artisan('jejakdana:import-shbj', $options)->assertExitCode(0);

            $this->assertSame(2, (int) $this->db()->table('harga_acuan')->count());
            $row = $this->db()->table('harga_acuan')->where('kode', 'SHBJ-001')->first();
            $this->assertNotNull($row);
            $this->assertSame((int) $surabaya->id, (int) $row->wilayah_id);
            $this->assertSame(2026, (int) $row->tahun);
            $this->assertSame('1234567890.50', $row->harga);
            $this->assertSame('shbj_daerah', $row->jenis_acuan);
            $this->assertSame('https://surabaya.go.id/shbj/2026', $row->sumber_url);
            $this->assertNotEmpty($row->diambil_pada);
            $this->assertSame('beton mutu k 250', $row->uraian_normalized);
            $this->assertSame(2, AuditLog::query()->where('aksi', 'import_shbj_csv')->count());
            $this->assertTrue(app(AuditLogger::class)->verifyChain()['valid']);
            $archives = Storage::disk('minio_archives')->allFiles();
            $this->assertCount(1, $archives);
            $this->assertStringContainsString('shbj_', $archives[0]);
        } finally {
            File::delete($csvPath);
        }
    }

    public function test_rejects_unknown_region_bad_source_url_and_invalid_reference_kind(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);
        $csvPath = storage_path('app/shbj-invalid-test.csv');
        File::put($csvPath, "kode,uraian,satuan,harga\nA-1,Pasir,m3,100\n");

        try {
            $this->artisan('jejakdana:import-shbj', [
                '--wilayah' => '999999', '--tahun' => '2026',
                '--source-url' => 'https://valid.example/shbj', '--file' => $csvPath,
            ])->assertExitCode(1);
            $this->artisan('jejakdana:import-shbj', [
                '--wilayah' => '3578', '--tahun' => '2026',
                '--source-url' => 'file:///etc/passwd', '--file' => $csvPath,
            ])->assertExitCode(1);
            $this->artisan('jejakdana:import-shbj', [
                '--wilayah' => '3578', '--tahun' => '2026', '--jenis-acuan' => 'manual',
                '--source-url' => 'https://valid.example/shbj', '--file' => $csvPath,
            ])->assertExitCode(1);

            $this->assertSame(0, (int) $this->db()->table('harga_acuan')->count());
            $this->assertSame(0, AuditLog::query()->where('aksi', 'import_shbj_csv')->count());
            $this->assertCount(0, Storage::disk('minio_archives')->allFiles());
        } finally {
            File::delete($csvPath);
        }
    }

    public function test_bad_rows_are_isolated_and_zero_or_missing_prices_are_not_imported(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);
        $csvPath = storage_path('app/shbj-partial-test.csv');
        File::put($csvPath, implode("\n", [
            'kode,uraian,satuan,harga',
            'OK-1,Beton ready mix,m3,"Rp 100.000,00"',
            'BAD-1,Pasir,m3,0',
            'BAD-2,,kg,5000',
            'BAD-3,Batu,kg,tidak diketahui',
        ])."\n");

        try {
            $this->artisan('jejakdana:import-shbj', [
                '--wilayah' => '3578', '--tahun' => '2026',
                '--source-url' => 'https://surabaya.go.id/shbj/2026', '--file' => $csvPath,
            ])->assertExitCode(0);

            $this->assertSame(1, (int) $this->db()->table('harga_acuan')->count());
            $this->assertSame('100000.00', $this->db()->table('harga_acuan')->value('harga'));
            $this->assertSame(1, AuditLog::query()->where('aksi', 'import_shbj_csv')->count());
        } finally {
            File::delete($csvPath);
        }
    }

    public function test_missing_required_csv_header_does_not_archive_or_import_rows(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);
        $csvPath = storage_path('app/shbj-missing-header-test.csv');
        File::put($csvPath, "name,unit,price\nCement,kg,5000\n");

        try {
            $this->artisan('jejakdana:import-shbj', [
                '--wilayah' => '3578', '--tahun' => '2026',
                '--source-url' => 'https://surabaya.go.id/shbj/2026', '--file' => $csvPath,
            ])->assertExitCode(1);

            $this->assertSame(0, (int) $this->db()->table('harga_acuan')->count());
            $this->assertSame(0, AuditLog::query()->where('aksi', 'import_shbj_csv')->count());
            $this->assertCount(0, Storage::disk('minio_archives')->allFiles());
        } finally {
            File::delete($csvPath);
        }
    }

    private function db(): ConnectionInterface
    {
        return $this->app['db']->connection();
    }
}
