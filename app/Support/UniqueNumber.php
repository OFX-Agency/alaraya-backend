<?php

namespace App\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a record whose number must be unique (order numbers, bill numbers) when two
 * people may save at the same moment. The database's unique index is the real guard:
 * if it rejects the number, the insert is retried and must pick a fresh number.
 */
final class UniqueNumber
{
    /**
     * @param  string  $column  The unique column; other unique errors are not retried.
     * @param  callable  $insert  Picks a number and inserts; called again after a clash.
     */
    public static function retry(string $column, callable $insert, int $attempts = 5): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // Savepoint: a failed insert is undone without aborting the caller's transaction.
                return DB::transaction(fn () => $insert());
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= $attempts || ! str_contains($e->getMessage(), $column)) {
                    throw $e;
                }
            }
        }
    }
}
