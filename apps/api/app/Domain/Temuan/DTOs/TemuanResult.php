<?php

declare(strict_types=1);

namespace App\Domain\Temuan\DTOs;

use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;

final readonly class TemuanResult
{
    /**
     * @param  array<string, mixed>  $detail
     */
    public function __construct(
        public JenisTemuan $jenis,
        public TingkatTemuan $tingkat,
        public string $judulNetral,
        public array $detail,
    ) {}
}
