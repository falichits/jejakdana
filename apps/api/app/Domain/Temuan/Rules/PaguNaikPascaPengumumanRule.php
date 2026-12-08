<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Illuminate\Support\Facades\DB;

class PaguNaikPascaPengumumanRule implements TemuanRuleInterface
{
    public function jenis(): JenisTemuan
    {
        return JenisTemuan::PaguNaikPascaPengumuman;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        $snapshots = DB::table('snapshot')
            ->where('paket_id', $paket->id)
            ->orderBy('diambil_pada')
            ->orderBy('id')
            ->get(['id', 'payload', 'diff', 'diambil_pada']);

        if ($snapshots->count() < 2) {
            return null;
        }

        $initialPagu = null;
        $latestPagu = null;

        foreach ($snapshots as $snap) {
            $payload = is_string($snap->payload) ? json_decode($snap->payload, true) : (array) $snap->payload;
            if (! is_array($payload) || ! isset($payload['pagu']) || ! is_numeric($payload['pagu'])) {
                continue;
            }
            $val = number_format((float) $payload['pagu'], 2, '.', '');
            if ($initialPagu === null) {
                $initialPagu = $val;
            }
            $latestPagu = $val;
        }

        if ($initialPagu === null || $latestPagu === null || bccomp($initialPagu, '0', 2) <= 0) {
            return null;
        }

        if (bccomp($latestPagu, $initialPagu, 2) <= 0) {
            return null;
        }

        $diff = bcsub($latestPagu, $initialPagu, 2);
        $pct = round((float) bcmul(bcdiv($diff, $initialPagu, 6), '100', 4), 2);
        $pctFormatted = number_format($pct, 1, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: $pct >= 10.0 ? TingkatTemuan::Perhatian : TingkatTemuan::Info,
            judulNetral: "Pagu paket tercatat meningkat +{$pctFormatted}% setelah pengumuman awal",
            detail: [
                'pagu_awal' => round((float) $initialPagu, 2),
                'pagu_terbaru' => round((float) $latestPagu, 2),
                'kenaikan_rupiah' => round((float) $diff, 2),
                'kenaikan_pct' => $pct,
            ],
        );
    }
}
