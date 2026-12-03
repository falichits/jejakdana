<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Illuminate\Database\Eloquent\Builder;

class PenyediaBerulangRule implements TemuanRuleInterface
{
    private const MIN_WINS_THRESHOLD = 3;

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::PenyediaBerulang;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->wilayah_id === null || $paket->tahun === null) {
            return null;
        }

        $pesertaWinnerIds = $paket->peserta()
            ->where('menang', true)
            ->pluck('penyedia_id')
            ->all();

        $kontrakWinnerIds = $paket->kontrak()
            ->pluck('penyedia_id')
            ->all();

        $candidatePenyediaIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            array_merge($pesertaWinnerIds, $kontrakWinnerIds)
        )));

        if ($candidatePenyediaIds === []) {
            return null;
        }

        $wilayahId = (int) $paket->wilayah_id;
        $tahunAkhir = (int) $paket->tahun;
        $tahunMulai = $tahunAkhir - 2;

        $bestPenyediaId = null;
        $bestCount = 0;

        foreach ($candidatePenyediaIds as $penyediaId) {
            $count = $this->countDistinctWonPackages($penyediaId, $wilayahId, $tahunMulai, $tahunAkhir);

            if ($count >= self::MIN_WINS_THRESHOLD && $count > $bestCount) {
                $bestCount = $count;
                $bestPenyediaId = $penyediaId;
            }
        }

        if ($bestPenyediaId === null) {
            return null;
        }

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Info,
            judulNetral: "Penyedia memenangkan {$bestCount} paket di wilayah ini dalam 3 tahun",
            detail: [
                'penyedia_id' => $bestPenyediaId,
                'wilayah_id' => $wilayahId,
                'jumlah_paket_3_tahun' => $bestCount,
                'rentang_tahun' => [$tahunMulai, $tahunAkhir],
            ],
        );
    }

    private function countDistinctWonPackages(int $penyediaId, int $wilayahId, int $tahunMulai, int $tahunAkhir): int
    {
        return (int) Paket::query()
            ->where('wilayah_id', $wilayahId)
            ->whereBetween('tahun', [$tahunMulai, $tahunAkhir])
            ->where(static function (Builder $query) use ($penyediaId): void {
                $query->whereExists(static function ($subQuery) use ($penyediaId): void {
                    $subQuery->selectRaw('1')
                        ->from('peserta')
                        ->whereColumn('peserta.paket_id', 'paket.id')
                        ->where('peserta.penyedia_id', $penyediaId)
                        ->where('peserta.menang', true);
                })->orWhereExists(static function ($subQuery) use ($penyediaId): void {
                    $subQuery->selectRaw('1')
                        ->from('kontrak')
                        ->whereColumn('kontrak.paket_id', 'paket.id')
                        ->where('kontrak.penyedia_id', $penyediaId);
                });
            })
            ->distinct()
            ->count('paket.id');
    }
}
