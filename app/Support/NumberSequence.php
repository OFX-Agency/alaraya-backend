<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Hands out increasing numbers (order numbers, bill numbers) safely when several
 * people save at the same moment. Each sequence is one row in `number_sequences`;
 * taking a number locks that single row, so concurrent saves wait their turn instead
 * of deadlocking or receiving the same number. A save that fails after taking a
 * number leaves a gap; numbers are never handed out twice.
 */
final class NumberSequence
{
    public static function next(string $name): int
    {
        return DB::transaction(function () use ($name) {
            $row = DB::table('number_sequences')->where('name', $name)->lockForUpdate()->first();
            if (! $row) {
                DB::table('number_sequences')->insertOrIgnore(['name' => $name, 'last_value' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('number_sequences')->where('name', $name)->lockForUpdate()->first();
            }

            $value = (int) $row->last_value + 1;
            DB::table('number_sequences')->where('name', $name)->update(['last_value' => $value, 'updated_at' => now()]);

            return $value;
        });
    }

    /** The number the next save will most likely get. Only a suggestion: nothing is reserved. */
    public static function peek(string $name): int
    {
        return (int) (DB::table('number_sequences')->where('name', $name)->value('last_value') ?? 0) + 1;
    }
}
