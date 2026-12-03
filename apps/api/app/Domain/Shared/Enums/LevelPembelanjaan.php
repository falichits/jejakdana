<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum LevelPembelanjaan: string
{
    case Pusat = 'pusat';
    case Provinsi = 'provinsi';
    case Kabkota = 'kabkota';
    case Kecamatan = 'kecamatan';
    case Desa = 'desa';
    case RtRw = 'rt_rw';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
