<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

class TenggatTerlampauiRule implements TemuanRuleInterface
{
    public function jenis(): JenisTemuan
    {
        return JenisTemuan::TenggatTerlampaui;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->jadwal_selesai === null || $paket->status === StatusPaket::Selesai) {
            return null;
        }

        $today = CarbonImmutable::today((string) config('app.timezone', 'Asia/Jakarta'));
        $dateString = $paket->jadwal_selesai instanceof DateTimeInterface
            ? $paket->jadwal_selesai->format('Y-m-d')
            : (string) $paket->jadwal_selesai;

        $jadwalSelesai = CarbonImmutable::parse($dateString, $today->getTimezone())->startOfDay();

        if (! $jadwalSelesai->lt($today)) {
            return null;
        }

        // Query fresh contract addenda from DB so in-memory relation caches cannot mask newly added addenda.
        $hasActiveAddendum = $paket->kontrak()
            ->where(static function (Builder $query): void {
                $query->whereNotNull('addendum_dari')
                    ->orWhere(static function (Builder $alasanQuery): void {
                        $alasanQuery->whereNotNull('alasan_addendum')
                            ->where('alasan_addendum', '!=', '');
                    });
            })
            ->whereNotNull('tanggal_selesai')
            ->whereDate('tanggal_selesai', '>=', $today->toDateString())
            ->exists();

        if ($hasActiveAddendum) {
            return null;
        }

        $hari = (int) $jadwalSelesai->diffInDays($today);
        $statusPaket = $paket->status instanceof StatusPaket ? $paket->status->value : (string) $paket->status;

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Prioritas,
            judulNetral: "Tenggat terlampaui {$hari} hari",
            detail: [
                'jadwal_selesai' => $jadwalSelesai->format('Y-m-d'),
                'hari_terlampaui' => $hari,
                'status_paket' => $statusPaket,
            ],
        );
    }
}
