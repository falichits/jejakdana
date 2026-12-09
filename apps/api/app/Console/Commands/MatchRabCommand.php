<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pengadaan\Services\RabMatcherService;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MatchRabCommand extends Command
{
    protected $signature = 'jejakdana:match-rab
        {--paket= : Optional package public_id UUID to match only one package}
        {--wilayah= : Optional BPS code prefix filter (e.g. 91 for Provinsi Papua)}
        {--tahun= : Optional budget year filter when matching all packages}';

    protected $description = 'Match RAB items against same-area, same-year reference prices and persist comparisons';

    public function handle(RabMatcherService $matcher, AuditLogger $auditLogger): int
    {
        $paketPublicId = trim((string) $this->option('paket'));
        $wilayahPrefix = trim((string) $this->option('wilayah'));
        $tahunOption = $this->option('tahun');
        $tahun = $tahunOption !== null && $tahunOption !== ''
            ? filter_var($tahunOption, FILTER_VALIDATE_INT)
            : null;

        if ($tahun === false || ($tahun !== null && ($tahun < 2000 || $tahun > 2100))) {
            $this->error('[FAIL] --tahun must be an integer between 2000 and 2100.');

            return self::FAILURE;
        }

        $query = DB::table('paket')
            ->whereExists(static function ($sub): void {
                $sub->selectRaw('1')
                    ->from('rab_item')
                    ->whereColumn('rab_item.paket_id', 'paket.id');
            })
            ->orderBy('paket.id');

        if ($paketPublicId !== '') {
            if (! DomainValueFormatter::isValidUuid($paketPublicId)) {
                $this->error('[FAIL] --paket must be a valid UUID public_id.');

                return self::FAILURE;
            }
            $query->where('paket.public_id', strtolower($paketPublicId));
        }

        if ($wilayahPrefix !== '') {
            if (! preg_match('/^\d{2,10}$/', $wilayahPrefix)) {
                $this->error('[FAIL] --wilayah must be a numeric BPS code (2 to 10 digits).');

                return self::FAILURE;
            }
            $query->join('wilayah as w_filter', 'w_filter.id', '=', 'paket.wilayah_id')
                ->where('w_filter.kode_bps', 'like', $wilayahPrefix.'%');
        }

        if ($tahun !== null) {
            $query->where('paket.tahun', $tahun);
        }

        $paketIds = $query->pluck('paket.id')->all();
        if ($paketIds === []) {
            $this->info('[OK] No packages with RAB items matched the criteria.');

            return self::SUCCESS;
        }

        $packagesProcessed = 0;
        $totalMatched = 0;
        $totalUnmatched = 0;

        foreach ($paketIds as $paketId) {
            $result = $matcher->comparePackage((int) $paketId);
            $packagesProcessed++;
            $totalMatched += $result['matched_count'];
            $totalUnmatched += $result['unmatched_count'];
        }

        $auditLogger->record(
            'system',
            'rab_matcher',
            'match_rab_batch',
            'paket',
            $paketPublicId !== '' ? strtolower($paketPublicId) : 'batch',
            [
                'tahun' => $tahun,
                'packages_processed' => $packagesProcessed,
                'matched_count' => $totalMatched,
                'unmatched_count' => $totalUnmatched,
            ],
        );

        CacheVersion::bump('paket');

        $this->info(sprintf(
            '[OK] Matched RAB items: packages=%d matched=%d unmatched=%d',
            $packagesProcessed,
            $totalMatched,
            $totalUnmatched,
        ));

        return self::SUCCESS;
    }
}
