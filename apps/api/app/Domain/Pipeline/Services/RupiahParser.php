<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

class RupiahParser
{
    /**
     * Missing-value markers that must always resolve to null rather than '0.00'.
     *
     * @var list<string>
     */
    private const MISSING_MARKERS = [
        '',
        '-',
        '--',
        'n/a',
        'na',
        'tidak ada',
        'belum ada',
        'nihil',
        'null',
        'none',
        't/a',
    ];

    /**
     * Parse an Indonesian Rupiah or plain numeric string into a 2-decimal string, or null when missing.
     */
    public static function parse(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $cleaned = preg_replace('/[\s\x{00A0}]+/u', ' ', $raw) ?? $raw;
        $cleaned = trim($cleaned);

        if (in_array(mb_strtolower($cleaned), self::MISSING_MARKERS, true)) {
            return null;
        }

        // Strip currency labels such as "Rp", "Rp.", "IDR"
        $cleaned = preg_replace('/^(?:rp\.?|idr)\s*/iu', '', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        // Handle Indonesian trailing ",-" (e.g. "Rp 500.000,-" -> "500.000,00") and ".-"
        $cleaned = preg_replace('/,-$/', ',00', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\.-$/', '', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        if (in_array(mb_strtolower($cleaned), self::MISSING_MARKERS, true) || preg_match('/\d/', $cleaned) !== 1) {
            return null;
        }

        $negative = false;
        if (str_starts_with($cleaned, '-')) {
            $negative = true;
            $cleaned = substr($cleaned, 1);
        } elseif (str_starts_with($cleaned, '+')) {
            $cleaned = substr($cleaned, 1);
        }

        $cleaned = trim($cleaned);
        if (preg_match('/^[0-9][0-9.,]*$/', $cleaned) !== 1) {
            return null;
        }

        $normalized = self::normalizeSeparators($cleaned);
        if ($normalized === null) {
            return null;
        }

        [$intPart, $fracPart] = array_pad(explode('.', $normalized, 2), 2, '');
        $intPart = ltrim($intPart, '0');
        if ($intPart === '') {
            $intPart = '0';
        }

        [$roundedInt, $roundedFrac] = self::roundToTwoDecimals($intPart, $fracPart);

        if ($negative && ($roundedInt !== '0' || $roundedFrac !== '00')) {
            return "-{$roundedInt}.{$roundedFrac}";
        }

        return "{$roundedInt}.{$roundedFrac}";
    }

    private static function normalizeSeparators(string $value): ?string
    {
        $hasComma = str_contains($value, ',');
        $hasDot = str_contains($value, '.');

        if ($hasComma && $hasDot) {
            $lastComma = (int) strrpos($value, ',');
            $lastDot = (int) strrpos($value, '.');

            if ($lastComma > $lastDot) {
                // Indonesian format: 4.950.000.000,00
                return str_replace(',', '.', str_replace('.', '', $value));
            }

            // English format: 4,950,000,000.00
            return str_replace(',', '', $value);
        }

        if ($hasComma) {
            if (preg_match('/^\d{1,3}(?:,\d{3})+$/', $value) === 1) {
                return str_replace(',', '', $value);
            }

            if (substr_count($value, ',') === 1) {
                return str_replace(',', '.', $value);
            }

            return null;
        }

        if ($hasDot) {
            $dotCount = substr_count($value, '.');
            if ($dotCount > 1) {
                // Multiple dots represent thousands grouping: 4.950.000.000
                return str_replace('.', '', $value);
            }

            // Single dot: "500.000" is Indonesian thousands; "4500000000.50" is decimal
            if (preg_match('/^\d{1,3}\.\d{3}$/', $value) === 1) {
                return str_replace('.', '', $value);
            }

            return $value;
        }

        return $value;
    }

    /**
     * Exact string rounding to 2 decimal places so 18-digit NUMERIC values never suffer float precision loss.
     *
     * @return array{0: string, 1: string}
     */
    private static function roundToTwoDecimals(string $intPart, string $fracPart): array
    {
        $fracDigits = preg_replace('/\D/', '', $fracPart) ?? '';
        if (strlen($fracDigits) <= 2) {
            return [$intPart, str_pad($fracDigits, 2, '0')];
        }

        $kept = substr($fracDigits, 0, 2);
        $nextDigit = (int) $fracDigits[2];

        if ($nextDigit < 5) {
            return [$intPart, $kept];
        }

        $cents = (int) $kept + 1;
        if ($cents < 100) {
            return [$intPart, str_pad((string) $cents, 2, '0', STR_PAD_LEFT)];
        }

        return [self::incrementDigitString($intPart), '00'];
    }

    private static function incrementDigitString(string $digits): string
    {
        $chars = str_split($digits);
        for ($i = count($chars) - 1; $i >= 0; $i--) {
            if ($chars[$i] !== '9') {
                $chars[$i] = (string) ((int) $chars[$i] + 1);

                return implode('', $chars);
            }
            $chars[$i] = '0';
        }

        return '1'.implode('', $chars);
    }
}
