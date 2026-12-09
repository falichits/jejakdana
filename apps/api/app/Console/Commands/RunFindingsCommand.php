<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Temuan\Services\TemuanEngine;
use Illuminate\Console\Command;

class RunFindingsCommand extends Command
{
    protected $signature = 'jejakdana:run-findings
        {--wilayah= : Optional BPS code prefix filter (e.g. 91 for Provinsi Papua)}
        {--lpse-prefix= : Optional lpse_kode prefix filter (e.g. spse_)}';

    protected $description = 'Evaluate deterministic findings rules across packages, refresh regional summaries, and log audit trail';

    public function handle(
        TemuanEngine $engine,
        BelanjaAggregationService $aggregationService,
        AuditLogger $auditLogger,
    ): int {
        $wilayahPrefix = trim((string) $this->option('wilayah'));
        if ($wilayahPrefix !== '' && ! preg_match('/^\d{2,10}$/', $wilayahPrefix)) {
            $this->error('[FAIL] --wilayah must be a numeric BPS code (2 to 10 digits).');

            return self::FAILURE;
        }

        $lpsePrefix = trim((string) $this->option('lpse-prefix'));
        $summary = $engine->evaluateAll(
            $lpsePrefix !== '' ? $lpsePrefix : null,
            $wilayahPrefix !== '' ? $wilayahPrefix : null,
        );

        $aggregationService->refreshWilayahSummary();

        $auditLogger->record(
            'system',
            'findings',
            'run_findings',
            'temuan',
            $summary['versi_algoritma'],
            $summary
        );

        $this->info(sprintf(
            '[OK] Findings evaluated: version=%s paket=%d active=%d deactivated=%d',
            $summary['versi_algoritma'],
            $summary['paket_evaluated'],
            $summary['findings_active'],
            $summary['findings_deactivated']
        ));

        return self::SUCCESS;
    }
}
