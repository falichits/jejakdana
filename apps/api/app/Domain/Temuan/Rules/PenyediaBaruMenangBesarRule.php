<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PenyediaBaruMenangBesarRule implements TemuanRuleInterface
{
    private const MIN_NILAI_BESAR = '5000000000.00';

    private const MAX_USIA_HARI = 365;

    public function jenis(): JenisTemuan
    {
        return JenisTemuan::PenyediaBaruMenangBesar;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        $nilaiRef = $paket->nilai_kontrak ?? $paket->pagu;
        if ($nilaiRef === null || ! is_numeric($nilaiRef)) {
            return null;
        }

        $nilaiStr = number_format((float) $nilaiRef, 2, '.', '');
        if (bccomp($nilaiStr, self::MIN_NILAI_BESAR, 2) < 0) {
            return null;
        }

        $winner = DB::table('kontrak as k')
            ->join('penyedia as p', 'p.id', '=', 'k.penyedia_id')
            ->where('k.paket_id', $paket->id)
            ->orderByDesc('k.id')
            ->first(['p.public_id', 'p.nama', 'p.tanggal_berdiri', 'k.tanggal_ttd', 'k.tanggal_mulai']);

        if ($winner === null) {
            $winner = DB::table('peserta as ps')
                ->join('penyedia as p', 'p.id', '=', 'ps.penyedia_id')
                ->where('ps.paket_id', $paket->id)
                ->where('ps.menang', true)
                ->first(['p.public_id', 'p.nama', 'p.tanggal_berdiri']);
        }

        if ($winner === null || $winner->tanggal_berdiri === null) {
            return null;
        }

        $berdiri = CarbonImmutable::parse((string) $winner->tanggal_berdiri)->startOfDay();
        $refDateRaw = ($winner->tanggal_ttd ?? null)
            ?? ($winner->tanggal_mulai ?? null)
            ?? $paket->jadwal_mulai?->toDateString()
            ?? "{$paket->tahun}-01-01";
        $refDate = CarbonImmutable::parse((string) $refDateRaw)->startOfDay();

        if ($refDate->lt($berdiri)) {
            return null;
        }

        $usiaHari = (int) $berdiri->diffInDays($refDate);
        if ($usiaHari > self::MAX_USIA_HARI) {
            return null;
        }

        $usiaBulan = max(1, (int) round($usiaHari / 30));
        $nilaiM = number_format((float) bcdiv($nilaiStr, '1000000000', 4), 2, ',', '.');

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Perhatian,
            judulNetral: "Penyedia berusia sekitar {$usiaBulan} bulan memenangkan paket Rp {$nilaiM} M",
            detail: [
                'penyedia_public_id' => (string) $winner->public_id,
                'tanggal_berdiri' => $berdiri->toDateString(),
                'usia_hari_saat_menang' => $usiaHari,
                'nilai_paket' => round((float) $nilaiStr, 2),
            ],
        );
    }
}
