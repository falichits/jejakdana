<?php

declare(strict_types=1);

namespace App\Domain\Shared\Enums;

enum StatusSumberPipeline: string
{
    case Aktif = 'aktif';
    case DiblokirBot = 'diblokir_bot';
    case RobotsDisallow = 'robots_disallow';
    case ErrorSementara = 'error_sementara';
    case ManualCsv = 'manual_csv';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
