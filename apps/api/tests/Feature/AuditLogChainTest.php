<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditLogChainTest extends TestCase
{
    use RefreshDatabase;

    public function test_hash_chain_verifies_cleanly_and_detects_metadata_tampering(): void
    {
        $logger = app(AuditLogger::class);
        $first = $logger->record('system', 'pipeline', 'import_csv', 'paket', '1', ['rows' => 10]);
        $second = $logger->record('system', 'findings', 'evaluate', 'paket', '1', ['found' => 2]);

        $this->assertSame(str_repeat('0', 64), $first->hash_prev);
        $this->assertSame($first->hash_self, $second->hash_prev);
        $this->assertSame(64, strlen($first->hash_self));
        $this->assertSame(64, strlen($second->hash_self));

        $this->artisan('jejakdana:audit-verify')
            ->expectsOutputToContain('[OK] Audit chain valid (2 rows verified)')
            ->assertExitCode(0);

        DB::table('audit_log')
            ->where('id', $first->id)
            ->update(['metadata' => json_encode(['rows' => 999], JSON_THROW_ON_ERROR)]);

        $this->artisan('jejakdana:audit-verify')
            ->expectsOutputToContain("BROKEN at id={$first->id}")
            ->assertExitCode(1);
    }

    public function test_hash_chain_detects_deleted_middle_row_or_broken_link(): void
    {
        $logger = app(AuditLogger::class);
        $logger->record('system', 'pipeline', 'discover', 'source', '1', ['step' => 1]);
        $second = $logger->record('system', 'pipeline', 'fetch', 'source', '1', ['step' => 2]);
        $third = $logger->record('system', 'pipeline', 'parse', 'paket', '42', ['step' => 3]);

        DB::table('audit_log')->where('id', $second->id)->delete();

        $result = $logger->verifyChain();

        $this->assertFalse($result['valid']);
        $this->assertSame($third->id, $result['broken_id']);
        $this->assertNotNull($result['reason']);

        $this->artisan('jejakdana:audit-verify')
            ->expectsOutputToContain("BROKEN at id={$third->id}")
            ->assertExitCode(1);
    }

    public function test_empty_audit_log_verifies_cleanly(): void
    {
        $result = app(AuditLogger::class)->verifyChain();

        $this->assertSame([
            'valid' => true,
            'checked' => 0,
            'broken_id' => null,
            'reason' => null,
        ], $result);

        $this->artisan('jejakdana:audit-verify')
            ->expectsOutputToContain('[OK] Audit chain valid (0 rows verified)')
            ->assertExitCode(0);
    }

    public function test_canonical_json_key_ordering_and_waktu_tampering_detection(): void
    {
        $logger = app(AuditLogger::class);

        // Postgres jsonb sorts object keys by key length first ("zz" before "aaa"),
        // whereas canonical hashing sorts recursively with ksort(..., SORT_STRING).
        $entry = $logger->record('admin', 'operator-1', 'moderate', 'laporan_warga', '77', [
            'zz' => 1,
            'aaa' => [
                'y' => 2,
                'b' => 1,
            ],
            'list' => ['second', 'first'],
            'url' => 'https://lpse.surabaya.go.id/eproc4/lelang/77',
            'catatan' => 'Perbaikan jalan Rungkut',
        ]);

        $this->assertInstanceOf(CarbonImmutable::class, $entry->waktu);
        $this->assertIsArray($entry->metadata);

        $result = $logger->verifyChain();
        $this->assertSame([
            'valid' => true,
            'checked' => 1,
            'broken_id' => null,
            'reason' => null,
        ], $result);

        DB::statement("SET TIME ZONE 'Asia/Jakarta'");
        try {
            $jakartaResult = $logger->verifyChain();
            $this->assertTrue($jakartaResult['valid']);
            $this->assertSame(1, $jakartaResult['checked']);
        } finally {
            DB::statement("SET TIME ZONE 'UTC'");
        }

        DB::table('audit_log')
            ->where('id', $entry->id)
            ->update(['waktu' => '2025-01-01 00:00:00+00']);

        $tampered = $logger->verifyChain();
        $this->assertFalse($tampered['valid']);
        $this->assertSame($entry->id, $tampered['broken_id']);
        $this->assertSame('hash_self mismatch', $tampered['reason']);
    }

    public function test_record_acquires_transaction_advisory_lock_and_model_enforces_guards(): void
    {
        $model = new AuditLog;
        $this->assertFalse($model->usesTimestamps());
        $this->assertNotEmpty($model->getFillable());
        $this->assertSame(['*'], $model->getGuarded());

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            app(AuditLogger::class)->record('system', 'cli', 'audit_check', 'audit_log', '0');
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $lockIndex = null;
        $latestHashIndex = null;

        foreach ($queries as $index => $sql) {
            if ($lockIndex === null && str_contains($sql, 'pg_advisory_xact_lock(982451653)')) {
                $lockIndex = $index;
            }
            if ($latestHashIndex === null && str_contains($sql, 'from "audit_log"') && str_contains($sql, 'order by "id" desc')) {
                $latestHashIndex = $index;
            }
        }

        $this->assertNotNull($lockIndex, 'Expected AuditLogger::record() to acquire pg_advisory_xact_lock(982451653)');
        $this->assertNotNull($latestHashIndex, 'Expected AuditLogger::record() to read latest audit_log row');
        $this->assertLessThan($latestHashIndex, $lockIndex);
    }
}
