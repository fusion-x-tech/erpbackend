<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Schema::hasColumn() asks information_schema every time. The tenant and branch
 * scopes need that answer on every single query, so remember it per process.
 */
class TableColumns
{
    /** @var array<string, bool> */
    private static array $known = [];

    public static function has(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";
        if (isset(self::$known[$key])) {
            return self::$known[$key];
        }
        $exists = Schema::hasColumn($table, $column);
        // On the console a migration may still add the column, so only a "yes" is kept there.
        if ($exists || !app()->runningInConsole()) {
            self::$known[$key] = $exists;
        }
        return $exists;
    }
}
