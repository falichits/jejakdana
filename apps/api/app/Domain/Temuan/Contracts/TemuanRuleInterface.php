<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Contracts;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Temuan\DTOs\TemuanResult;

interface TemuanRuleInterface
{
    public function jenis(): JenisTemuan;

    public function evaluate(Paket $paket): ?TemuanResult;
}
