<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Exceptions\CircuitOpenException;
use App\Domain\Pipeline\Exceptions\RobotsDisallowedException;
use App\Domain\Pipeline\Models\PipelineRun;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\LpseHtmlParser;
use App\Domain\Pipeline\Services\PaketNormalizer;
use App\Domain\Pipeline\Services\PaketPersistenceService;
use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use App\Jobs\Pipeline\DiscoverSourceJob;
use App\Jobs\Pipeline\FetchArchiveJob;
use App\Jobs\Pipeline\ParseNormalizeJob;
use Database\Seeders\TestFixtureSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\ProvisioningPlan;
use RuntimeException;
use Tests\TestCase;

class CsvImportPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_archives_normalizes_and_records_pipeline_run(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures/lpse_surabaya_sample.csv',
        ])->assertExitCode(0);

        $this->assertSame(4, Paket::query()->count());
        $this->assertSame(4, Snapshot::query()->count());
        $this->assertSame(1, PipelineRun::query()->where('status', 'success')->count());
        $this->assertSame(1, AuditLog::query()->where('aksi', 'import_csv')->count());

        $archivedFiles = Storage::disk('minio_archives')->allFiles();
        $this->assertCount(1, $archivedFiles);
        $this->assertStringEndsWith('.csv', $archivedFiles[0]);
        $this->assertSame(
            File::get(base_path('tests/Fixtures/lpse_surabaya_sample.csv')),
            Storage::disk('minio_archives')->get($archivedFiles[0])
        );

        $paketRungkut = Paket::query()->where('kode_paket', '10045101')->firstOrFail();
        $this->assertSame('B.S.', $paketRungkut->ppk_inisial);
        $this->assertSame('4950000000.00', $paketRungkut->pagu);
        $this->assertNull($paketRungkut->nilai_kontrak);

        $snapshotPayloadRaw = (string) DB::table('snapshot')->where('paket_id', $paketRungkut->id)->value('payload');
        $this->assertStringNotContainsString('Budi Santoso', $snapshotPayloadRaw);
        $this->assertStringNotContainsString('01.234.567.8-609.000', $snapshotPayloadRaw);
        $this->assertStringNotContainsString('012345678609000', $snapshotPayloadRaw);
        $this->assertSame(
            PiiSanitizer::hmacNpwp('01.234.567.8-609.000'),
            Penyedia::query()->where('nama', 'PT Karya Jalan Nusantara')->value('npwp_hmac')
        );

        $surabayaSummary = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '3578')
            ->where('tahun', 2026)
            ->first();
        $this->assertNotNull($surabayaSummary);
        $this->assertTrue((bool) $surabayaSummary->has_data);

        $rungkutSummary = DB::table('mv_wilayah_ringkasan')
            ->where('kode_bps', '357803')
            ->where('tahun', 2026)
            ->first();
        $this->assertNotNull($rungkutSummary);
        $this->assertTrue((bool) $rungkutSummary->has_data);

        $this->artisan('jejakdana:audit-verify')->assertExitCode(0);
    }

    public function test_csv_import_rerun_is_idempotent_without_duplicate_snapshots(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures/lpse_surabaya_sample.csv',
        ])->assertExitCode(0);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures/lpse_surabaya_sample.csv',
        ])->assertExitCode(0);

        $this->assertSame(4, Paket::query()->count());
        $this->assertSame(4, Snapshot::query()->count());
        $this->assertSame(2, PipelineRun::query()->where('status', 'success')->count());
        $this->assertSame(2, AuditLog::query()->where('aksi', 'import_csv')->count());
    }

    public function test_csv_import_rejects_unknown_source_or_missing_file(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'unknown_source',
            '--file' => 'tests/Fixtures/lpse_surabaya_sample.csv',
        ])->assertExitCode(1);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures/does_not_exist.csv',
        ])->assertExitCode(1);

        $this->assertSame(0, Paket::query()->count());
        $this->assertCount(0, Storage::disk('minio_archives')->allFiles());
    }

    public function test_parse_normalize_job_parses_archived_html_and_persists_paket(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $source = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();
        $html = File::get(base_path('tests/Fixtures/lpse_surabaya_sample.html'));
        $archiveKey = 'lpse_surabaya/2026/12/03/sample-detail.html';
        $sourceUrl = 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';

        Storage::disk('minio_archives')->put($archiveKey, $html);

        $job = new ParseNormalizeJob($source->id, $archiveKey, $sourceUrl);
        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertSame('pipeline', $job->queue);
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff);

        $job->handle(
            app(LpseHtmlParser::class),
            app(PaketNormalizer::class),
            app(PaketPersistenceService::class)
        );

        $this->assertSame(1, Paket::query()->count());
        $this->assertSame(1, Snapshot::query()->count());

        $paket = Paket::query()->where('kode_paket', '10045099')->firstOrFail();
        $this->assertSame('B.S.', $paket->ppk_inisial);
        $this->assertSame('4950000000.00', $paket->pagu);

        $snapshot = Snapshot::query()->where('paket_id', $paket->id)->firstOrFail();
        $this->assertSame($archiveKey, $snapshot->raw_archive_key);
        $rawPayload = (string) DB::table('snapshot')->where('id', $snapshot->id)->value('payload');
        $this->assertStringNotContainsString('Budi Santoso', $rawPayload);
        $this->assertStringNotContainsString('01.234.567.8-609.000', $rawPayload);
    }

    public function test_csv_import_rejects_directory_non_csv_extension_and_traversal_paths(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures',
        ])->assertExitCode(1);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => 'tests/Fixtures/lpse_surabaya_sample.html',
        ])->assertExitCode(1);

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => '../../etc/passwd',
        ])->assertExitCode(1);

        $this->assertSame(0, Paket::query()->count());
        $this->assertCount(0, Storage::disk('minio_archives')->allFiles());
    }

    public function test_csv_import_isolates_per_row_errors_and_marks_partial_or_failed_run(): void
    {
        Log::spy();
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $partialCsvPath = storage_path('app/test-partial-import.csv');
        $failedCsvPath = storage_path('app/test-failed-import.csv');

        File::put($partialCsvPath, implode("\n", [
            'kode_paket,tahun,nama,jenis,metode,pagu,hps,nilai_kontrak,status,instansi,satker,sumber_dana,ppk,lokasi_text,jadwal_mulai,jadwal_selesai,penyedia_nama,penyedia_npwp,sumber_url',
            '10045201,2026,Peningkatan Drainase Sukolilo,Pekerjaan Konstruksi,Tender,"Rp 1.500.000.000,00","Rp 1.450.000.000,00",,Aktif,Pemerintah Daerah Kota Surabaya,Dinas Sumber Daya Air dan Bina Marga Kota Surabaya,APBD,"Ir. Andi Pratama, S.T.",Kecamatan Sukolilo - Kota Surabaya,2026-02-01,2026-08-01,PT Sukolilo Konstruksi,05.111.222.3-609.000,https://lpse.surabaya.go.id/eproc4/lelang/10045201/pengumumanlelang',
            ',2026,,Pekerjaan Konstruksi,Tender,"Rp 900.000.000,00",,,,,,APBD,"Rahasia Nama Panjang, S.T.",Kecamatan Rungkut,,,,,',
        ])."\n");

        File::put($failedCsvPath, implode("\n", [
            'kode_paket,tahun,nama,sumber_url',
            ',2026,,',
        ])."\n");

        try {
            $this->artisan('jejakdana:import-csv', [
                '--source' => 'lpse_surabaya',
                '--file' => $partialCsvPath,
            ])->assertExitCode(0);

            $this->assertSame(1, Paket::query()->count());
            $partialRun = PipelineRun::query()->latest('id')->firstOrFail();
            $this->assertSame('partial', $partialRun->status);
            $this->assertSame(2, $partialRun->fetched_count);
            $this->assertSame(1, $partialRun->parsed_count);
            $this->assertSame(1, $partialRun->changed_count);
            $this->assertNotNull($partialRun->error_summary);
            $this->assertStringNotContainsString('Rahasia Nama Panjang', $partialRun->error_summary);

            $this->artisan('jejakdana:import-csv', [
                '--source' => 'lpse_surabaya',
                '--file' => $failedCsvPath,
            ])->assertExitCode(1);

            $failedRun = PipelineRun::query()->latest('id')->firstOrFail();
            $this->assertSame('failed', $failedRun->status);
            $this->assertSame(0, $failedRun->parsed_count);
            $this->assertSame(2, AuditLog::query()->where('aksi', 'import_csv')->count());
            Log::shouldHaveReceived('warning')->twice();
        } finally {
            File::delete([$partialCsvPath, $failedCsvPath]);
        }
    }

    public function test_discover_source_and_fetch_archive_jobs_chain_respecting_robots_and_circuit_breaker(): void
    {
        Cache::flush();
        Queue::fake();
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        config([
            'jejakdana.rate_limit_min_ms' => 0,
            'jejakdana.rate_limit_max_ms' => 0,
            'jejakdana.rate_limit_jitter_pct' => 0,
        ]);

        $this->app->instance(DnsResolverInterface::class, new class implements DnsResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['103.24.56.10'];
            }
        });

        $source = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();
        $detailHtml = File::get(base_path('tests/Fixtures/lpse_surabaya_sample.html'));

        Http::fake([
            'https://lpse.surabaya.go.id/robots.txt' => Http::response("User-agent: *\nAllow: /eproc4/lelang\n", 200),
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response(
                '<html><body>
                    <a href="/eproc4/lelang/10045099/pengumumanlelang">Paket 1</a>
                    <a href="https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang">Paket 1 Dup</a>
                    <a href="/eproc4/lelang/10045099/jadwal">Jadwal</a>
                    <a href="https://evil.example.com/eproc4/lelang/999/pengumumanlelang">Off-site</a>
                </body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
            'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang' => Http::response(
                $detailHtml,
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
        ]);

        $discoverJob = new DiscoverSourceJob($source->id);
        $this->assertInstanceOf(ShouldQueue::class, $discoverJob);
        $this->assertSame('pipeline', $discoverJob->queue);
        $this->assertSame(3, $discoverJob->tries);
        $this->assertSame([60, 300, 900], $discoverJob->backoff);

        $discoverJob->handle(
            app(CircuitBreaker::class),
            app(RobotsChecker::class),
            app(SafeHttpClient::class)
        );

        Queue::assertPushedOn('pipeline', FetchArchiveJob::class, static function (FetchArchiveJob $job) use ($source): bool {
            return $job->pipelineSourceId === $source->id
                && $job->detailUrl === 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';
        });
        Queue::assertPushed(FetchArchiveJob::class, 1);

        $fetchJob = new FetchArchiveJob($source->id, 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang');
        $this->assertInstanceOf(ShouldQueue::class, $fetchJob);
        $this->assertSame('pipeline', $fetchJob->queue);
        $this->assertSame(3, $fetchJob->tries);
        $this->assertSame([60, 300, 900], $fetchJob->backoff);

        $fetchJob->handle(
            app(CircuitBreaker::class),
            app(RobotsChecker::class),
            app(SafeHttpClient::class),
            app(ArchiveStorageService::class)
        );

        $archivedFiles = Storage::disk('minio_archives')->allFiles();
        $this->assertCount(1, $archivedFiles);
        $expectedKey = $archivedFiles[0];

        Queue::assertPushedOn('pipeline', ParseNormalizeJob::class, static function (ParseNormalizeJob $job) use ($source, $expectedKey): bool {
            return $job->pipelineSourceId === $source->id
                && $job->rawArchiveKey === $expectedKey
                && $job->sourceUrl === 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';
        });

        // Respect RobotsChecker disallow
        Cache::flush();
        $sidoarjo = PipelineSource::query()->where('kode', 'lpse_sidoarjo')->firstOrFail();
        Http::fake([
            'https://lpse.sidoarjokab.go.id/robots.txt' => Http::response("User-agent: *\nDisallow: /eproc4/lelang\n", 200),
        ]);

        try {
            (new DiscoverSourceJob($sidoarjo->id))->handle(
                app(CircuitBreaker::class),
                app(RobotsChecker::class),
                app(SafeHttpClient::class)
            );
            $this->fail('Expected RobotsDisallowedException when robots.txt disallows /eproc4/lelang.');
        } catch (RobotsDisallowedException) {
            $this->assertSame(StatusSumberPipeline::RobotsDisallow, $sidoarjo->fresh()->status);
        }

        // Respect CircuitBreaker open state
        $malang = PipelineSource::query()->where('kode', 'lpse_malang')->firstOrFail();
        $cb = app(CircuitBreaker::class);
        $cb->recordFailure($malang);
        $cb->recordFailure($malang->fresh());
        $cb->recordFailure($malang->fresh());

        $this->expectException(CircuitOpenException::class);
        (new DiscoverSourceJob($malang->id))->handle(
            $cb,
            app(RobotsChecker::class),
            app(SafeHttpClient::class)
        );
    }

    public function test_horizon_config_lists_pipeline_queue_for_workers(): void
    {
        $defaultQueues = config('horizon.defaults.supervisor-1.queue');
        $this->assertIsArray($defaultQueues);
        $this->assertContains('pipeline', $defaultQueues);

        $plan = ProvisioningPlan::get('test-master')->parsed;
        foreach (['local', 'production'] as $env) {
            $this->assertArrayHasKey($env, $plan);
            $queuesInEnv = [];
            foreach ($plan[$env] as $supervisorOptions) {
                $rawQueues = is_array($supervisorOptions->queue)
                    ? $supervisorOptions->queue
                    : explode(',', (string) $supervisorOptions->queue);
                array_push($queuesInEnv, ...array_map('trim', $rawQueues));
            }
            $this->assertContains('pipeline', $queuesInEnv, "Horizon environment [{$env}] must listen on pipeline queue.");
        }

        $this->assertGreaterThan(
            (int) config('horizon.defaults.supervisor-1.timeout'),
            (int) config('queue.connections.redis.retry_after')
        );
    }

    public function test_bot_block_preserves_diblokir_bot_after_circuit_opens_and_robots_503_is_transient(): void
    {
        Cache::flush();
        $this->seed(TestFixtureSeeder::class);

        config([
            'jejakdana.rate_limit_min_ms' => 0,
            'jejakdana.rate_limit_max_ms' => 0,
            'jejakdana.rate_limit_jitter_pct' => 0,
        ]);

        $this->app->instance(DnsResolverInterface::class, new class implements DnsResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['103.24.56.10'];
            }
        });

        // (a) 3rd consecutive bot block must keep status = diblokir_bot with circuit_open_until set
        $surabaya = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();

        Http::fake([
            'https://lpse.surabaya.go.id/robots.txt' => Http::response("User-agent: *\nAllow: /eproc4/lelang\n", 200),
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response(
                '<html><title>Attention Required! | Cloudflare</title></html>',
                403,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
        ]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                (new DiscoverSourceJob($surabaya->id))->handle(
                    app(CircuitBreaker::class),
                    app(RobotsChecker::class),
                    app(SafeHttpClient::class)
                );
                $this->fail('Expected RuntimeException on bot block response.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $afterThirdBlock = $surabaya->fresh();
        $this->assertSame(3, $afterThirdBlock->consecutive_failures);
        $this->assertNotNull($afterThirdBlock->circuit_open_until);
        $this->assertSame(StatusSumberPipeline::DiblokirBot, $afterThirdBlock->status);

        // (b) Transient 503 on /robots.txt must record a transient failure without marking robots_disallow
        Cache::flush();
        $sidoarjo = PipelineSource::query()->where('kode', 'lpse_sidoarjo')->firstOrFail();

        Http::fake([
            'https://lpse.sidoarjokab.go.id/robots.txt' => Http::response('Service Unavailable', 503),
        ]);

        try {
            (new DiscoverSourceJob($sidoarjo->id))->handle(
                app(CircuitBreaker::class),
                app(RobotsChecker::class),
                app(SafeHttpClient::class)
            );
            $this->fail('Expected RuntimeException on transient 503 /robots.txt failure.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(RobotsDisallowedException::class, $e);
        }

        $afterRobots503 = $sidoarjo->fresh();
        $this->assertTrue($afterRobots503->robots_allowed);
        $this->assertSame(StatusSumberPipeline::Aktif, $afterRobots503->status);
        $this->assertSame(1, $afterRobots503->consecutive_failures);
    }

    public function test_pipeline_error_summary_redacts_16_digit_npwp_and_sql_tails_and_orders_parse_job_completion(): void
    {
        Storage::fake('minio_archives');
        $this->seed(TestFixtureSeeder::class);

        $source = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();

        // 1. Mock ArchiveStorageService failure containing 15-digit, 16-digit NIK-NPWP formats, and SQL tail during CSV import
        $csvPath = storage_path('app/test-npwp16-error.csv');
        File::put($csvPath, "kode_paket,tahun,nama,sumber_url\n10045999,2026,Paket Uji,https://lpse.surabaya.go.id/eproc4/lelang/10045999\n");

        $failingArchive = new class extends ArchiveStorageService
        {
            public function store(string $sourceKode, string $extension, string $rawContent): array
            {
                throw new RuntimeException(
                    'Failed NPWP 01.234.567.8-609.000 nik16=3578012345678901 spaced=3578 0123 4567 8901 dotted=3578.0123.4567.8901 (SQL: insert into penyedia values (3578012345678901))'
                );
            }
        };
        $this->app->instance(ArchiveStorageService::class, $failingArchive);

        try {
            $this->artisan('jejakdana:import-csv', [
                '--source' => 'lpse_surabaya',
                '--file' => $csvPath,
            ])->assertExitCode(1);

            $csvFailedRun = PipelineRun::query()->latest('id')->firstOrFail();
            $this->assertSame('failed', $csvFailedRun->status);
            $this->assertNotNull($csvFailedRun->error_summary);
            $this->assertStringNotContainsString('01.234.567.8-609.000', $csvFailedRun->error_summary);
            $this->assertStringNotContainsString('3578012345678901', $csvFailedRun->error_summary);
            $this->assertStringNotContainsString('3578 0123 4567 8901', $csvFailedRun->error_summary);
            $this->assertStringNotContainsString('3578.0123.4567.8901', $csvFailedRun->error_summary);
            $this->assertStringNotContainsString('(SQL:', $csvFailedRun->error_summary);
            $this->assertStringContainsString('[REDACTED_NPWP]', $csvFailedRun->error_summary);
        } finally {
            File::delete($csvPath);
        }

        // 2. ParseNormalizeJob: failure in post-persistence step (AuditLogger) must leave run as failed (never flipped from success) and redact 16-digit NPWP
        $html = File::get(base_path('tests/Fixtures/lpse_surabaya_sample.html'));
        $archiveKey = 'lpse_surabaya/2026/12/03/sample-order-test.html';
        $sourceUrl = 'https://lpse.surabaya.go.id/eproc4/lelang/10045099/pengumumanlelang';
        Storage::disk('minio_archives')->put($archiveKey, $html);

        $failingAuditLogger = new class extends AuditLogger
        {
            public function record(string $aktorTipe, string $aktorId, string $aksi, string $objekTipe, string $objekId, array $metadata = []): AuditLog
            {
                throw new RuntimeException('Audit write failed for 3578012345678901 and 3578.0123.4567.8901 (Connection: pgsql, SQL: insert into audit_log ...)');
            }
        };

        $job = new ParseNormalizeJob($source->id, $archiveKey, $sourceUrl);
        $caughtAuditError = false;
        try {
            $job->handle(
                app(LpseHtmlParser::class),
                app(PaketNormalizer::class),
                app(PaketPersistenceService::class),
                app(BelanjaAggregationService::class),
                $failingAuditLogger
            );
        } catch (RuntimeException) {
            $caughtAuditError = true;
        }
        $this->assertTrue($caughtAuditError, 'Expected RuntimeException when AuditLogger fails.');

        $parseFailedRun = PipelineRun::query()->latest('id')->firstOrFail();
        $this->assertSame('failed', $parseFailedRun->status);
        $this->assertSame(0, $parseFailedRun->parsed_count);
        $this->assertNotNull($parseFailedRun->error_summary);
        $this->assertStringNotContainsString('3578012345678901', $parseFailedRun->error_summary);
        $this->assertStringNotContainsString('3578.0123.4567.8901', $parseFailedRun->error_summary);
        $this->assertStringNotContainsString('(Connection:', $parseFailedRun->error_summary);
        $this->assertStringContainsString('[REDACTED_NPWP]', $parseFailedRun->error_summary);
    }

    public function test_discover_source_job_does_not_falsely_flag_bare_words_on_http_200_and_enforces_cf_mitigated_header(): void
    {
        Cache::flush();
        Queue::fake();
        $this->seed(TestFixtureSeeder::class);

        config([
            'jejakdana.rate_limit_min_ms' => 0,
            'jejakdana.rate_limit_max_ms' => 0,
            'jejakdana.rate_limit_jitter_pct' => 0,
        ]);

        $this->app->instance(DnsResolverInterface::class, new class implements DnsResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['103.24.56.10'];
            }
        });

        $surabaya = PipelineSource::query()->where('kode', 'lpse_surabaya')->firstOrFail();

        Http::fake([
            'https://lpse.surabaya.go.id/robots.txt' => Http::response("User-agent: *\nAllow: /eproc4/lelang\n", 200),
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response(
                '<html><body><p>Powered by Cloudflare, no captcha required, access denied only for admins.</p><a href="/eproc4/lelang/10045099/pengumumanlelang">Tender</a></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
        ]);

        (new DiscoverSourceJob($surabaya->id))->handle(
            app(CircuitBreaker::class),
            app(RobotsChecker::class),
            app(SafeHttpClient::class)
        );

        Queue::assertPushed(FetchArchiveJob::class, 1);
        $this->assertSame(StatusSumberPipeline::Aktif, $surabaya->fresh()->status);

        // HTTP 200 with cf-mitigated header MUST still be flagged as diblokir_bot
        $malang = PipelineSource::query()->where('kode', 'lpse_malang')->firstOrFail();
        Http::fake([
            'https://lpse.malangkota.go.id/robots.txt' => Http::response("User-agent: *\nAllow: /eproc4/lelang\n", 200),
            'https://lpse.malangkota.go.id/eproc4/lelang' => Http::response(
                '<html><body>Challenge</body></html>',
                200,
                ['Content-Type' => 'text/html', 'cf-mitigated' => 'challenge']
            ),
        ]);

        $caughtCfMitigated = false;
        try {
            (new DiscoverSourceJob($malang->id))->handle(
                app(CircuitBreaker::class),
                app(RobotsChecker::class),
                app(SafeHttpClient::class)
            );
        } catch (RuntimeException) {
            $caughtCfMitigated = true;
        }
        $this->assertTrue($caughtCfMitigated, 'Expected RuntimeException when cf-mitigated header is present.');
        $this->assertSame(StatusSumberPipeline::DiblokirBot, $malang->fresh()->status);
    }
}
