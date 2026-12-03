<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum StatusPpid: string
{
    case Draft = 'draft';
    case Terkirim = 'terkirim';
    case Dijawab = 'dijawab';
    case Terlambat = 'terlambat';
    case Keberatan = 'keberatan';
    case Sengketa = 'sengketa';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
