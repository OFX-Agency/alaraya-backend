<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Store every money amount as DECIMAL(15,2):
 * - policies.covenant_amount was DOUBLE (floating point, can drift);
 * - ship_order_data.noloans was BIGINT (could not hold piasters);
 * - transport_receipts amounts were DECIMAL(8,2) (max 999,999.99);
 * - driver_extras.extra_amount was DECIMAL(10,2).
 * Every change only widens the column, so existing values are kept (a DOUBLE
 * with more than two decimals is rounded to the piaster). Columns that already
 * have the target type are skipped, so the migration is idempotent.
 *
 * down() is a no-op on purpose: narrowing back could cut off real amounts.
 * MySQL/MariaDB only; SQLite does not enforce column types.
 */
return new class extends Migration
{
    private const TRANSPORT_RECEIPT_AMOUNTS = [
        'army_scales', 'roads_and_bridges', 'road_cards', 'governorate_voucher', 'tips', 'official_receipts',
        'overnight_leave', 'tarif_receipts', 'third_party_car_rental', 'customs_clearance', 'bill_of_lading_amendment',
        'third_party_vehicle_leave', 'brokers', 'vgm', 'x_ray', 'data_entry', 'yard_receipts', 'port_authority_receipts',
        'port_weight_fees', 'agency_receipts', 'explosives_receipt', 'bascule_scale_receipt', 'cashier_receipt',
        'reweighing_receipt', 'sina_marine_receipts', 'tunnel_ferry_receipts', 'container_repair_receipt', 'port_receipts',
        'x_ray_leave', 'allocation', 'guarantee', 'form',
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->widen('policies', 'covenant_amount', 'NULL');
        $this->widen('ship_order_data', 'noloans', 'NOT NULL DEFAULT 0');
        $this->widen('driver_extras', 'extra_amount', 'NOT NULL DEFAULT 0');
        foreach (self::TRANSPORT_RECEIPT_AMOUNTS as $column) {
            $this->widen('transport_receipts', $column, 'NULL');
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }

    private function widen(string $table, string $column, string $nullability): void
    {
        $info = DB::selectOne(
            'SELECT DATA_TYPE AS type, NUMERIC_PRECISION AS `precision`, NUMERIC_SCALE AS scale
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
        if (! $info) {
            return;
        }
        if (strtolower($info->type) === 'decimal' && (int) $info->precision >= 15 && (int) $info->scale === 2) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` DECIMAL(15,2) {$nullability}");
    }
};
