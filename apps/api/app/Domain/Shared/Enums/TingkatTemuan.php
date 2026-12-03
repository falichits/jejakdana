<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum TingkatTemuan: string
{
    case Info = 'info';
    case Perhatian = 'perhatian';
    case Prioritas = 'prioritas';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
