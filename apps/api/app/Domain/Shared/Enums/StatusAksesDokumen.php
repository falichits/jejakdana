<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum StatusAksesDokumen: string
{
    case Terbuka = 'terbuka';
    case PerluPermohonan = 'perlu_permohonan';
    case TidakTersedia = 'tidak_tersedia';
    case Gagal = 'gagal';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
