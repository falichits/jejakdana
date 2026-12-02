<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum ProvenanceLabel: string
{
    case Resmi = 'resmi';
    case Portal = 'portal';
    case Permohonan = 'permohonan';
    case Warga = 'warga';
    case Sistem = 'sistem';
    case BelumTersedia = 'belum_tersedia';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
