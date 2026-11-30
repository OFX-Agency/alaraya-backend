<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Enforce one-to-one and no-duplicate rules the code already assumes:
 * one operating order per ship order, and no repeated car/driver/factory links.
 *
 * Existing data is never changed. If a table already contains duplicates the
 * constraint is skipped and the duplicates are written to the log, so they can
 * be cleaned up by hand and the migration re-run (it is idempotent).
 */
return new class extends Migration
{
    /** index name => [table, columns] */
    private const UNIQUES = [
        'operating_orders_ship_order_unique' => ['operating_orders', ['ship_order_data_id']],
        'operating_order_vehicles_unique' => ['operating_order_vehicles', ['operating_order_id', 'vehicle_id']],
        'operating_order_drivers_unique' => ['operating_order_drivers', ['operating_order_id', 'driver_id']],
        'ship_line_client_factories_unique' => ['ship_line_client_factories', ['ship_line_client_id', 'factory_id']],
    ];

    public function up(): void
    {
        foreach (self::UNIQUES as $name => [$table, $columns]) {
            if ($this->indexExists($table, $name)) {
                continue;
            }

            $duplicates = DB::table($table)->select($columns)->selectRaw('COUNT(*) AS copies')
                ->groupBy($columns)->havingRaw('COUNT(*) > 1')->limit(50)->get();
            if ($duplicates->isNotEmpty()) {
                Log::warning("Unique index {$name} skipped: {$table} has duplicate rows.", ['examples' => $duplicates->toArray()]);

                continue;
            }

            Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $name));
        }
    }

    public function down(): void
    {
        foreach (self::UNIQUES as $name => [$table, $columns]) {
            if ($this->indexExists($table, $name)) {
                $this->keepForeignKeyIndex($table, $columns[0], $name);
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($name));
            }
        }
    }

    /**
     * MySQL drops the index it created automatically for a foreign key once another
     * index covers that column, and refuses to drop an index a foreign key relies on.
     * Before dropping one of our indexes, make sure the column keeps an index of its own.
     */
    private function keepForeignKeyIndex(string $table, string $column, string $droppingIndex): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        $isForeignKey = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
        if (! $isForeignKey) {
            return;
        }
        $covered = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->where('SEQ_IN_INDEX', 1)
            ->where('INDEX_NAME', '!=', $droppingIndex)
            ->exists();
        if (! $covered) {
            Schema::table($table, fn (Blueprint $t) => $t->index([$column], "{$table}_{$column}_fk_index"));
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$table}')"))->contains('name', $name);
        }

        return DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
