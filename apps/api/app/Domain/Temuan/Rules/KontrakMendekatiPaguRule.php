<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;

class KontrakMendekatiPaguRule implements TemuanRuleInterface
{
    private const THRESHOLD_RATIO = '0.995';

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::KontrakMendekatiPagu;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->pagu === null || $paket->nilai_kontrak === null) {
            return null;
        }

        $paguStr = $this->toDecimalString($paket->pagu);
        $nilaiKontrakStr = $this->toDecimalString($paket->nilai_kontrak);

        if ($paguStr === null || $nilaiKontrakStr === null || bccomp($paguStr, '0', 2) <= 0) {
            return null;
        }

        $ratio = bcdiv($nilaiKontrakStr, $paguStr, 8);
        if (bccomp($ratio, self::THRESHOLD_RATIO, 8) < 0) {
            return null;
        }

        $rasioPct = round((float) bcmul($ratio, '100', 6), 2);
        $pctFormatted = number_format($rasioPct, 1, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Info,
            judulNetral: "Nilai kontrak {$pctFormatted}% dari pagu",
            detail: [
                'pagu' => round((float) $paguStr, 2),
                'nilai_kontrak' => round((float) $nilaiKontrakStr, 2),
                'rasio_pct' => $rasioPct,
            ],
        );
    }

    private function toDecimalString(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) === 1) {
                return $trimmed;
            }
        }

        if (! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
