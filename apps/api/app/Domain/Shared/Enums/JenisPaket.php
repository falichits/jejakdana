<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum JenisPaket: string
{
    case Barang = 'barang';
    case Konstruksi = 'konstruksi';
    case JasaKonsultansi = 'jasa_konsultansi';
    case JasaLainnya = 'jasa_lainnya';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
