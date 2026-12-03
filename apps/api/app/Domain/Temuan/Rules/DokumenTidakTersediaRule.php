<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Rules;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;

class DokumenTidakTersediaRule implements TemuanRuleInterface
{
    public function jenis(): JenisTemuan
    {
        return JenisTemuan::DokumenTidakTersedia;
    }

    public function evaluate(Paket $paket): ?TemuanResult
    {
        if ($paket->status !== StatusPaket::Selesai) {
            return null;
        }

        $openDocCount = $paket->dokumen()
            ->whereIn('tipe', ['kontrak', 'rab'])
            ->where('status_akses', StatusAksesDokumen::Terbuka->value)
            ->count();

        if ($openDocCount > 0) {
            return null;
        }

        return new TemuanResult(
            jenis: $this->jenis(),
            tingkat: TingkatTemuan::Perhatian,
            judulNetral: 'Dokumen kontrak dan RAB belum terpublikasi',
            detail: [
                'status_paket' => StatusPaket::Selesai->value,
                'dokumen_terbuka_count' => 0,
            ],
        );
    }
}
