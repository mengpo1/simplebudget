<?php

namespace App\Exports;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One reading of the database for a whole export (docs/EXPORTS.md): a single transaction, read-only,
 * that sees the data as it was when it began (REPEATABLE READ). What is written elsewhere while the
 * file is being sent is in none of it: the lines, their history and what refers to them agree.
 */
final class Snapshot
{
    public static function read(Closure $write): void
    {
        DB::transaction(function () use ($write) {
            // Only a transaction that begins here chooses how it reads: inside another one, it reads as that one does.
            if (DB::transactionLevel() === 1) {
                DB::statement('set transaction isolation level repeatable read, read only');
            }
            $write();
        });
    }
}
