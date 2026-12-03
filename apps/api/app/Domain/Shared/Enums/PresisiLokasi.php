<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum PresisiLokasi: string
{
    case Koordinat = 'koordinat';
    case Desa = 'desa';
    case Kecamatan = 'kecamatan';
    case Kabkota = 'kabkota';
    case Provinsi = 'provinsi';
    case TidakDiketahui = 'tidak_diketahui';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
