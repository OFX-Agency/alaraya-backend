<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Counters for order numbers (ORD-…-0001) and bill numbers (BL-00001), so two people
 * saving at the same moment never get the same number. Each counter starts from the
 * highest number already in use; existing rows are not changed. Idempotent: an
 * existing counter is only ever moved forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('number_sequences')) {
            Schema::create('number_sequences', function (Blueprint $table) {
                $table->string('name')->primary();
                $table->unsignedBigInteger('last_value')->default(0);
                $table->timestamps();
            });
        }

        // Only numbers in the exact system format count, so one hand-typed value
        // (e.g. ORD-2025-12345678) cannot push a counter into the millions.
        $this->startAt('ship_order', $this->highestSuffix('ship_order_data', 'order_number', 'ORD-%', '/^ORD-\d{4}-\d{2}-\d{2}-(\d{4,6})$/'));
        $this->startAt('policy', $this->highestSuffix('policies', 'policy_number', 'BL-%', '/^BL-(\d{5,6})$/'));
    }

    public function down(): void
    {
        Schema::dropIfExists('number_sequences');
    }

    /** Highest sequence among values matching the system format (deleted bills included). */
    private function highestSuffix(string $table, string $column, string $like, string $pattern): int
    {
        $max = 0;
        foreach (DB::table($table)->where($column, 'like', $like)->select($column)->cursor() as $row) {
            if (preg_match($pattern, (string) $row->{$column}, $match)) {
                $max = max($max, (int) $match[1]);
            }
        }

        return $max;
    }

    private function startAt(string $name, int $value): void
    {
        $current = DB::table('number_sequences')->where('name', $name)->value('last_value');
        if ($current === null) {
            DB::table('number_sequences')->insert(['name' => $name, 'last_value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ((int) $current < $value) {
            DB::table('number_sequences')->where('name', $name)->update(['last_value' => $value, 'updated_at' => now()]);
        }
    }
};
