<?php

declare(strict_types=1);

namespace App\Domain\Partisipasi\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Business-day calculator compliant with UU No. 14 Tahun 2008 (KIP):
 * 10 working days initial deadline + 7 working days extension, excluding weekends and `hari_libur`.
 */
class HariKerjaCalculator
{
    public const TENGGAT_AWAL_HARI_KERJA = 10;

    public const TENGGAT_PERPANJANGAN_HARI_KERJA = 7;

    /**
     * @return array{tenggat_awal: CarbonImmutable, tenggat_perpanjangan: CarbonImmutable}
     */
    public function calculatePpidDeadlines(CarbonImmutable $tanggalKirim): array
    {
        $holidays = $this->loadHolidaySet($tanggalKirim, $tanggalKirim->addDays(60));
        $tenggatAwal = $this->addWorkingDays($tanggalKirim, self::TENGGAT_AWAL_HARI_KERJA, $holidays);
        $tenggatPerpanjangan = $this->addWorkingDays($tenggatAwal, self::TENGGAT_PERPANJANGAN_HARI_KERJA, $holidays);

        return [
            'tenggat_awal' => $tenggatAwal,
            'tenggat_perpanjangan' => $tenggatPerpanjangan,
        ];
    }

    /**
     * @param  array<string, true>|null  $holidays
     */
    public function addWorkingDays(CarbonImmutable $start, int $workingDays, ?array $holidays = null): CarbonImmutable
    {
        $holidays ??= $this->loadHolidaySet($start, $start->addDays(max(30, $workingDays * 3)));
        $cursor = $start->startOfDay();
        $added = 0;

        while ($added < $workingDays) {
            $cursor = $cursor->addDay();
            if ($cursor->isWeekend()) {
                continue;
            }
            if (isset($holidays[$cursor->toDateString()])) {
                continue;
            }
            $added++;
        }

        return $cursor;
    }

    /**
     * @return array<string, true>
     */
    private function loadHolidaySet(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = DB::table('hari_libur')
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()])
            ->pluck('tanggal')
            ->all();

        $set = [];
        foreach ($dates as $d) {
            $set[(string) $d] = true;
        }

        return $set;
    }
}
