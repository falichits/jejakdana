<?php

declare(strict_types=1);

namespace App\Domain\Shared\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PostgresCheckConstraint
{
    /**
     * Add a PostgreSQL IN CHECK constraint for a column.
     *
     * @param  list<string>  $allowed
     */
    public static function addIn(string $table, string $column, string $constraint, array $allowed): void
    {
        if ($allowed === []) {
            throw new InvalidArgumentException("Allowed values for {$table}.{$column} must not be empty.");
        }

        foreach ([$table, $column, $constraint] as $identifier) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
                throw new InvalidArgumentException("Invalid PostgreSQL identifier: {$identifier}");
            }
        }

        $quoted = implode(', ', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $allowed
        ));

        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK ({$column} IN ({$quoted}))");
    }
}
