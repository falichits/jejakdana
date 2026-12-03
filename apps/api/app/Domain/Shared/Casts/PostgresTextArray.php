<?php

declare(strict_types=1);

namespace App\Domain\Shared\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Cast PostgreSQL TEXT[] columns cleanly between PHP string lists and Postgres array literals.
 *
 * @implements CastsAttributes<list<string>|null, list<string>|string|null>
 */
class PostgresTextArray implements CastsAttributes
{
    /**
     * Transform the Postgres TEXT[] attribute from database representation to a PHP array.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return array_values(array_map(static fn (mixed $item): string => (string) $item, $value));
        }

        $raw = trim((string) $value);
        if ($raw === '' || $raw === '{}') {
            return [];
        }

        if (! str_starts_with($raw, '{') || ! str_ends_with($raw, '}')) {
            return [$raw];
        }

        $inner = substr($raw, 1, -1);
        $items = [];
        $current = '';
        $inQuotes = false;
        $wasQuoted = false;
        $length = strlen($inner);

        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];

            if ($inQuotes) {
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $inner[++$i];
                } elseif ($char === '"') {
                    $inQuotes = false;
                } else {
                    $current .= $char;
                }

                continue;
            }

            if ($char === '"') {
                $inQuotes = true;
                $wasQuoted = true;

                continue;
            }

            if ($char === ',') {
                if ($wasQuoted || strcasecmp($current, 'NULL') !== 0) {
                    $items[] = $current;
                }
                $current = '';
                $wasQuoted = false;

                continue;
            }

            $current .= $char;
        }

        if ($wasQuoted || ($current !== '' && strcasecmp($current, 'NULL') !== 0)) {
            $items[] = $current;
        }

        return $items;
    }

    /**
     * Prepare a PHP array or Postgres array literal for database storage as TEXT[].
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException("Attribute [{$key}] must be an array, Postgres literal string, or null.");
        }

        if ($value === []) {
            return '{}';
        }

        $encoded = array_map(static function (mixed $item): string {
            $str = (string) $item;
            if ($str !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $str) === 1 && strcasecmp($str, 'NULL') !== 0) {
                return $str;
            }

            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $str);

            return '"'.$escaped.'"';
        }, array_values($value));

        return '{'.implode(',', $encoded).'}';
    }
}
