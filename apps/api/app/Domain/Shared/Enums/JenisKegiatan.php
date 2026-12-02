<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum JenisKegiatan: string
{
    case Proyek = 'proyek';
    case Operasional = 'operasional';
    case Hibah = 'hibah';
    case Bansos = 'bansos';
    case Gaji = 'gaji';
    case Perjalanan = 'perjalanan';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
