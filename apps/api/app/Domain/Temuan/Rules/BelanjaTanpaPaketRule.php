<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Illuminate\Support\Facades\DB;

class BelanjaTanpaPaketRule implements TemuanRuleInterface
{
    private const MIN_GAP_PCT = 25.0;

    private const MIN_GAP_RUPIAH = '100000000.00';

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::BelanjaTanpaPaket;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->kegiatan_id === null) {
            return null;
        }

        $kegiatan = DB::table('kegiatan')
            ->where('id', $paket->kegiatan_id)
            ->first(['id', 'kode', 'nama', 'jenis', 'pagu']);

        if ($kegiatan === null || (string) $kegiatan->jenis !== JenisKegiatan::Proyek->value) {
            return null;
        }

        $kegiatanPagu = number_format((float) $kegiatan->pagu, 2, '.', '');
        if (bccomp($kegiatanPagu, '0', 2) <= 0) {
            return null;
        }

        $linkedTotal = (string) (DB::table('paket')
            ->where('kegiatan_id', $kegiatan->id)
            ->whereNotNull('pagu')
            ->sum('pagu') ?? '0');
        $linkedStr = number_format((float) $linkedTotal, 2, '.', '');

        $gap = bcsub($kegiatanPagu, $linkedStr, 2);
        if (bccomp($gap, self::MIN_GAP_RUPIAH, 2) < 0) {
            return null;
        }

        $gapPct = round((float) bcmul(bcdiv($gap, $kegiatanPagu, 6), '100', 4), 2);
        if ($gapPct < self::MIN_GAP_PCT) {
            return null;
        }

        $pctFormatted = number_format($gapPct, 1, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Info,
            judulNetral: "Sebagian pagu kegiatan proyek ({$pctFormatted}%) belum terhubung ke paket pengadaan",
            detail: [
                'kegiatan_kode' => (string) $kegiatan->kode,
                'pagu_kegiatan' => round((float) $kegiatanPagu, 2),
                'total_pagu_paket' => round((float) $linkedStr, 2),
                'selisih_belum_terhubung' => round((float) $gap, 2),
                'selisih_pct' => $gapPct,
            ],
        );
    }
}
