<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Sql
{
    /** Cast a (JSON) column to text so LIKE works on MySQL, PostgreSQL and SQLite. */
    public static function text(string $column): string
    {
        $type = DB::connection()->getDriverName() === 'mysql' || DB::connection()->getDriverName() === 'mariadb' ? 'CHAR' : 'TEXT';
        return "CAST($column AS $type)";
    }

    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
