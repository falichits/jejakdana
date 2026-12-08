<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Illuminate\Support\Facades\DB;

class HargaDiAtasAcuanRule implements TemuanRuleInterface
{
    private const PRIORITAS_THRESHOLD_PCT = 25.0;

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::HargaDiAtasAcuan;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        $exceeded = DB::table('rab_perbandingan as rp')
            ->join('rab_item as ri', 'ri.id', '=', 'rp.rab_item_id')
            ->where('ri.paket_id', $paket->id)
            ->where('rp.di_atas_acuan', true)
            ->orderByDesc('rp.selisih_pct')
            ->get(['ri.uraian', 'rp.selisih_pct', 'rp.selisih_rupiah', 'rp.toleransi_pct']);

        if ($exceeded->isEmpty()) {
            return null;
        }

        $count = $exceeded->count();
        $maxPct = round((float) $exceeded->first()->selisih_pct, 2);
        $tingkat = $maxPct >= self::PRIORITAS_THRESHOLD_PCT
            ? TingkatTemuan::Prioritas
            : TingkatTemuan::Perhatian;

        $pctFormatted = number_format($maxPct, 1, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: $tingkat,
            judulNetral: "{$count} item RAB di atas batas toleransi harga acuan (+{$pctFormatted}%)",
            detail: [
                'jumlah_item_di_atas_acuan' => $count,
                'selisih_tertinggi_pct' => $maxPct,
                'contoh_uraian' => (string) $exceeded->first()->uraian,
            ],
        );
    }
}
