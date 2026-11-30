<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Several foreign keys were ON DELETE CASCADE, so deleting a car, driver, client,
 * shipping line, destination, factory, treasury or user silently erased trips,
 * driver additions, order links and the treasury ledger. They become RESTRICT
 * (or SET NULL for the optional policies.user_id): the delete is refused instead.
 *
 * Only the delete rule changes; no row is modified. Each key is looked up in
 * information_schema, so the migration is idempotent and works whatever the
 * constraint is called. A missing key is only added when no orphan rows exist,
 * otherwise it is skipped with a warning in the log.
 *
 * MySQL/MariaDB only. SQLite (tests) keeps the original keys; the application
 * refuses these deletes as well.
 */
return new class extends Migration
{
    /** [table, column, referenced table, rule after migration, rule before migration] */
    private const KEYS = [
        ['vehicle_driver_assignments', 'vehicle_id', 'vehicles', 'RESTRICT', 'CASCADE'],
        ['vehicle_driver_assignments', 'driver_id', 'drivers', 'RESTRICT', 'CASCADE'],
        ['operating_order_vehicles', 'vehicle_id', 'vehicles', 'RESTRICT', 'CASCADE'],
        ['operating_order_drivers', 'driver_id', 'drivers', 'RESTRICT', 'CASCADE'],
        ['ship_line_clients', 'client_id', 'clients', 'RESTRICT', 'CASCADE'],
        ['ship_line_clients', 'shipping_line_id', 'shipping_lines', 'RESTRICT', 'CASCADE'],
        ['ship_line_clients', 'destination_id', 'destinations', 'RESTRICT', 'CASCADE'],
        ['ship_line_client_factories', 'factory_id', 'factories', 'RESTRICT', 'CASCADE'],
        ['treasury_transactions', 'receivable_id', 'treasuries', 'RESTRICT', 'CASCADE'],
        ['treasury_transactions', 'payable_id', 'treasuries', 'RESTRICT', 'CASCADE'],
        ['treasury_transactions', 'user_id', 'users', 'RESTRICT', 'CASCADE'],
        ['treasury_deductions', 'treasury_id', 'treasuries', 'RESTRICT', 'CASCADE'],
        ['treasury_deductions', 'user_id', 'users', 'RESTRICT', 'CASCADE'],
        ['treasury_shift_handles', 'treasury_id', 'treasuries', 'RESTRICT', 'CASCADE'],
        ['treasury_shift_handles', 'user_id', 'users', 'RESTRICT', 'CASCADE'],
        ['policies', 'user_id', 'users', 'SET NULL', 'CASCADE'],
    ];

    public function up(): void
    {
        $this->apply(3);
    }

    public function down(): void
    {
        $this->apply(4);
    }

    private function apply(int $ruleIndex): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::KEYS as $key) {
            [$table, $column, $references] = $key;
            $this->setDeleteRule($table, $column, $references, $key[$ruleIndex]);
        }
    }

    private function setDeleteRule(string $table, string $column, string $references, string $rule): void
    {
        $existing = DB::selectOne(
            'SELECT k.CONSTRAINT_NAME AS name, r.DELETE_RULE AS delete_rule
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.COLUMN_NAME = ?
                AND k.REFERENCED_TABLE_NAME = ?
              LIMIT 1',
            [$table, $column, $references]
        );

        if ($existing && strtoupper($existing->delete_rule) === $rule) {
            return;
        }

        if (! $existing) {
            $orphans = DB::table($table)
                ->whereNotNull($column)
                ->whereNotExists(fn ($q) => $q->from($references)->whereColumn("{$references}.id", "{$table}.{$column}"))
                ->count();
            if ($orphans > 0) {
                Log::warning("Foreign key {$table}.{$column} not added: {$orphans} rows point to missing {$references}.");

                return;
            }
        }

        $name = $existing->name ?? "{$table}_{$column}_foreign";
        // MySQL DDL is not transactional. An existing key proves there are no orphan
        // rows, so re-adding it right after dropping it cannot fail on data.
        if ($existing) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$name}`");
        }
        DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` FOREIGN KEY (`{$column}`) REFERENCES `{$references}` (`id`) ON DELETE {$rule}");
    }
};
