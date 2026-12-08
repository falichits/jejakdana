<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Illuminate\Support\Facades\DB;

class AddendumPerpanjanganRule implements TemuanRuleInterface
{
    public function jenis(): JenisTemuan
    {
        return JenisTemuan::AddendumPerpanjangan;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        $addenda = DB::table('kontrak as a')
            ->join('kontrak as base', 'base.id', '=', 'a.addendum_dari')
            ->where('a.paket_id', $paket->id)
            ->whereNotNull('a.addendum_dari')
            ->orderBy('a.id')
            ->get([
                'a.id',
                'a.nilai as nilai_baru',
                'base.nilai as nilai_awal',
                'a.tanggal_selesai as selesai_baru',
                'base.tanggal_selesai as selesai_awal',
                'a.alasan_addendum',
            ]);

        if ($addenda->isEmpty()) {
            return null;
        }

        $count = $addenda->count();
        $hasTimeExtension = false;
        $hasValueIncrease = false;

        foreach ($addenda as $row) {
            if ($row->selesai_baru !== null && $row->selesai_awal !== null && strcmp((string) $row->selesai_baru, (string) $row->selesai_awal) > 0) {
                $hasTimeExtension = true;
            }
            if (bccomp((string) $row->nilai_baru, (string) $row->nilai_awal, 2) > 0) {
                $hasValueIncrease = true;
            }
        }

        if (! $hasValueIncrease && $count < 2) {
            return null;
        }

        $tingkat = ($count >= 2 || ($hasTimeExtension && $hasValueIncrease))
            ? TingkatTemuan::Perhatian
            : TingkatTemuan::Info;

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: $tingkat,
            judulNetral: "Kontrak tercatat memiliki {$count} addendum perubahan jadwal atau nilai",
            detail: [
                'jumlah_addendum' => $count,
                'perpanjangan_waktu' => $hasTimeExtension,
                'kenaikan_nilai' => $hasValueIncrease,
            ],
        );
    }
}
