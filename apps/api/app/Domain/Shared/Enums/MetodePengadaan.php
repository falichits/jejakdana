<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum MetodePengadaan: string
{
    case Tender = 'tender';
    case TenderCepat = 'tender_cepat';
    case Seleksi = 'seleksi';
    case PenunjukanLangsung = 'penunjukan_langsung';
    case PengadaanLangsung = 'pengadaan_langsung';
    case Swakelola = 'swakelola';
    case EPurchasing = 'e_purchasing';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
