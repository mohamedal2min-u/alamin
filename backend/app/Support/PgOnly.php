<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Raw SQL that only PostgreSQL understands (partial indexes, CHECK constraints
 * with PostgreSQL syntax, NULLS NOT DISTINCT ...). On MySQL/MariaDB and SQLite
 * the statement is skipped; the application validates the same rules itself.
 */
final class PgOnly
{
    public static function statement(string $sql): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return true;
        }

        return DB::statement($sql);
    }
}
