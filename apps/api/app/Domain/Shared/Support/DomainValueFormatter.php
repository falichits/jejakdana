<?php

declare(strict_types=1);

namespace App\Domain\Shared\Support;

use App\Domain\Wilayah\Models\Wilayah;

final class DomainValueFormatter
{
    /**
     * Validate canonical hyphenated UUID format before passing values to PostgreSQL UUID columns.
     */
    public static function isValidUuid(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
            $value
        ) === 1;
    }

    /**
     * Format a decimal monetary column with 2 fractional digits while returning null on empty or malformed values.
     */
    public static function formatDecimal(string|int|float|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value) && ! is_finite($value)) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '' || preg_match('/^[+-]?\d+(?:\.\d+)?\z/', $trimmed) !== 1) {
            return null;
        }

        return bcadd($trimmed, '0', 2);
    }

    /**
     * Format an administrative region summary for API payloads.
     *
     * @return array{kode_bps: string, nama: string, tipe: string}|null
     */
    public static function formatWilayah(?Wilayah $wilayah): ?array
    {
        if ($wilayah === null) {
            return null;
        }

        return [
            'kode_bps' => (string) $wilayah->kode_bps,
            'nama' => (string) $wilayah->nama,
            'tipe' => (string) $wilayah->tipe,
        ];
    }
}
