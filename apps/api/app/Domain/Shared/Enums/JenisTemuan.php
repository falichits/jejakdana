<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum JenisTemuan: string
{
    case TenggatTerlampaui = 'tenggat_terlampaui';
    case KontrakMendekatiPagu = 'kontrak_mendekati_pagu';
    case HargaDiAtasAcuan = 'harga_di_atas_acuan';
    case PenyediaBerulang = 'penyedia_berulang';
    case PenunjukanLangsungTinggi = 'penunjukan_langsung_tinggi';
    case AddendumPerpanjangan = 'addendum_perpanjangan';
    case PaguNaikPascaPengumuman = 'pagu_naik_pasca_pengumuman';
    case DokumenTidakTersedia = 'dokumen_tidak_tersedia';
    case BelanjaTanpaPaket = 'belanja_tanpa_paket';
    case PenyediaBaruMenangBesar = 'penyedia_baru_menang_besar';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
