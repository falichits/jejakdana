<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum StatusModerasi: string
{
    case Menunggu = 'menunggu';
    case Tampil = 'tampil';
    case Tersembunyi = 'tersembunyi';
    case Ditolak = 'ditolak';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
