<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the queries the lists, reports and treasury pages run most:
 * newest-first lists, date ranges, active (non-cancelled) receipts, the
 * treasury ledger and container search. Adding an index never changes data.
 * Each index is skipped when it already exists, so the migration is idempotent.
 */
return new class extends Migration
{
    /** index name => [table, columns] */
    private const INDEXES = [
        'ship_order_data_created_at_index' => ['ship_order_data', ['created_at']],
        'ship_order_data_type_created_at_index' => ['ship_order_data', ['order_type', 'created_at']],
        'policies_created_at_id_index' => ['policies', ['created_at', 'id']],
        'policies_order_clearance_index' => ['policies', ['ship_order_data_id', 'clearance_date']],
        'transport_receipts_order_active_index' => ['transport_receipts', ['ship_order_id', 'cancelled_at']],
        'transport_receipts_policy_active_index' => ['transport_receipts', ['policy_id', 'cancelled_at']],
        'treasury_deductions_ledger_index' => ['treasury_deductions', ['treasury_id', 'type', 'created_at']],
        'treasury_transactions_receivable_date_index' => ['treasury_transactions', ['receivable_id', 'created_at']],
        'treasury_transactions_payable_date_index' => ['treasury_transactions', ['payable_id', 'created_at']],
        'ship_containers_details_number_index' => ['ship_containers_details', ['container_number']],
        'vehicles_office_name_index' => ['vehicles', ['office_name']],
        'activity_log_created_at_index' => ['activity_log', ['created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (Schema::hasTable($table) && ! $this->indexExists($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (Schema::hasTable($table) && $this->indexExists($table, $name)) {
                $this->keepForeignKeyIndex($table, $columns[0], $name);
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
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
