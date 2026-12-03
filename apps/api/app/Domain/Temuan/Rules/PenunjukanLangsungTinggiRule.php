<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;

class PenunjukanLangsungTinggiRule implements TemuanRuleInterface
{
    private const MIN_INSTANSI_PACKAGES = 3;

    /**
     * @var list<string>
     */
    private const NON_TENDER_METODES = [
        MetodePengadaan::PenunjukanLangsung->value,
        MetodePengadaan::PengadaanLangsung->value,
        MetodePengadaan::Swakelola->value,
    ];

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::PenunjukanLangsungTinggi;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->instansi_id === null || $paket->tahun === null) {
            return null;
        }

        $metodeValue = $paket->metode instanceof MetodePengadaan
            ? $paket->metode->value
            : (string) $paket->metode;

        if (! in_array($metodeValue, self::NON_TENDER_METODES, true)) {
            return null;
        }

        $stats = Paket::query()
            ->where('instansi_id', $paket->instansi_id)
            ->where('tahun', $paket->tahun)
            ->selectRaw(
                'COUNT(*) AS total_count, COUNT(*) FILTER (WHERE metode IN (?, ?, ?)) AS non_tender_count',
                self::NON_TENDER_METODES
            )
            ->first();

        $totalCount = (int) ($stats->total_count ?? 0);
        $nonTenderCount = (int) ($stats->non_tender_count ?? 0);

        // Exact integer equivalent of (non_tender / total) > 0.40 without float precision loss.
        if ($totalCount < self::MIN_INSTANSI_PACKAGES || ($nonTenderCount * 5) <= ($totalCount * 2)) {
            return null;
        }

        $proporsiPct = round(($nonTenderCount / $totalCount) * 100, 1);
        $pctFormatted = number_format($proporsiPct, 1, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Perhatian,
            judulNetral: "Proporsi pengadaan non-tender instansi mencapai {$pctFormatted}%",
            detail: [
                'instansi_id' => (int) $paket->instansi_id,
                'tahun' => (int) $paket->tahun,
                'non_tender_count' => $nonTenderCount,
                'total_paket_instansi' => $totalCount,
                'proporsi_pct' => $proporsiPct,
            ],
        );
    }
}
