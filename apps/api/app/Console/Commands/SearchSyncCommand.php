<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Search\Services\MeilisearchIndexService;
use Illuminate\Console\Command;
use Throwable;

class SearchSyncCommand extends Command
{
    protected $signature = 'jejakdana:search-sync';

    protected $description = 'Sync paket, penyedia, and wilayah search documents to Meilisearch';

    public function handle(MeilisearchIndexService $indexService): int
    {
        try {
            $summary = $indexService->syncAll(true);
        } catch (Throwable $e) {
            $this->error(sprintf('[FAIL] Meilisearch sync failed: %s', PiiSanitizer::sanitizeErrorMessage($e)));

            return self::FAILURE;
        }

        $this->info(sprintf(
            '[OK] Meilisearch sync complete: paket=%d penyedia=%d wilayah=%d tasks=%d',
            $summary['paket'],
            $summary['penyedia'],
            $summary['wilayah'],
            $summary['tasks'],
        ));

        return self::SUCCESS;
    }
}
