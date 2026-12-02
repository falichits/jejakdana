<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum StatusPaket: string
{
    case Draft = 'draft';
    case Aktif = 'aktif';
    case Selesai = 'selesai';
    case Gagal = 'gagal';
    case Dibatalkan = 'dibatalkan';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
