<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Temuan\Services\TemuanEngine;
use Illuminate\Console\Command;

class RunFindingsCommand extends Command
{
    protected $signature = 'jejakdana:run-findings';

    protected $description = 'Evaluate deterministic findings rules across all packages, refresh regional summaries, and log audit trail';

    public function handle(
        TemuanEngine $engine,
        BelanjaAggregationService $aggregationService,
        AuditLogger $auditLogger,
    ): int {
        $summary = $engine->evaluateAll();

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
