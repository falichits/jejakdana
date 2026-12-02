<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditLogger;
use Illuminate\Console\Command;

class AuditVerifyCommand extends Command
{
    protected $signature = 'jejakdana:audit-verify';

    protected $description = 'Verify the integrity of the tamper-evident audit_log hash chain';

    public function handle(AuditLogger $logger): int
    {
        $result = $logger->verifyChain();

        if ($result['valid']) {
            $this->info(sprintf('[OK] Audit chain valid (%d rows verified)', $result['checked']));

            return self::SUCCESS;
        }

        $this->error(sprintf(
            '[FAIL] Audit chain BROKEN at id=%d: %s',
            $result['broken_id'] ?? 0,
            $result['reason'] ?? 'unknown error'
        ));

        return self::FAILURE;
    }
}
