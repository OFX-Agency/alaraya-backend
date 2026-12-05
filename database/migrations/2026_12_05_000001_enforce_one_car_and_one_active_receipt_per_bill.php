<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Two rules the app already follows, now guaranteed by the database:
 * - a bill (policy) has at most one car assignment;
 * - a bill has at most one active (not cancelled) transport receipt. A computed column,
 *   active_policy_id, holds policy_id only while the receipt is active, and is unique.
 *
 * No row is changed. If live data already breaks a rule, that index is skipped and the
 * offending bills are written to the log; fix them and run the migration again
 * (it is idempotent).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->indexExists('vehicle_driver_assignments', 'vehicle_driver_assignments_policy_unique')) {
            $duplicates = DB::table('vehicle_driver_assignments')->select('policy_id', DB::raw('COUNT(*) AS cars'))
                ->groupBy('policy_id')->havingRaw('COUNT(*) > 1')->limit(50)->get();
            if ($duplicates->isEmpty()) {
                Schema::table('vehicle_driver_assignments', fn (Blueprint $t) => $t->unique('policy_id', 'vehicle_driver_assignments_policy_unique'));
            } else {
                Log::warning('One-car-per-bill index skipped: bills with several cars.', ['examples' => $duplicates->toArray()]);
            }
        }

        // Needs the cancellation columns from 2026_10_10 (always present when migrations run in date order).
        if (! Schema::hasColumn('transport_receipts', 'cancelled_at')) {
            return;
        }

        if (! Schema::hasColumn('transport_receipts', 'active_policy_id')) {
            Schema::table('transport_receipts', function (Blueprint $t) {
                $t->unsignedBigInteger('active_policy_id')->nullable()
                    ->virtualAs('CASE WHEN cancelled_at IS NULL THEN policy_id END');
            });
        }
        if (! $this->indexExists('transport_receipts', 'transport_receipts_active_policy_unique')) {
            $duplicates = DB::table('transport_receipts')->whereNull('cancelled_at')
                ->select('policy_id', DB::raw('COUNT(*) AS receipts'))
                ->groupBy('policy_id')->havingRaw('COUNT(*) > 1')->limit(50)->get();
            if ($duplicates->isEmpty()) {
                Schema::table('transport_receipts', fn (Blueprint $t) => $t->unique('active_policy_id', 'transport_receipts_active_policy_unique'));
            } else {
                Log::warning('One-active-receipt-per-bill index skipped: bills with several active receipts.', ['examples' => $duplicates->toArray()]);
            }
        }
    }

    public function down(): void
    {
        if ($this->indexExists('transport_receipts', 'transport_receipts_active_policy_unique')) {
            Schema::table('transport_receipts', fn (Blueprint $t) => $t->dropUnique('transport_receipts_active_policy_unique'));
        }
        if (Schema::hasColumn('transport_receipts', 'active_policy_id')) {
            Schema::table('transport_receipts', fn (Blueprint $t) => $t->dropColumn('active_policy_id'));
        }
        if ($this->indexExists('vehicle_driver_assignments', 'vehicle_driver_assignments_policy_unique')) {
            // MySQL needs an index on the policy_id foreign key once the unique index is gone.
            Schema::table('vehicle_driver_assignments', function (Blueprint $t) {
                if (! $this->indexExists('vehicle_driver_assignments', 'vehicle_driver_assignments_policy_id_fk_index')) {
                    $t->index('policy_id', 'vehicle_driver_assignments_policy_id_fk_index');
                }
                $t->dropUnique('vehicle_driver_assignments_policy_unique');
            });
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$table}')"))->contains('name', $name);
        }

        return DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)->where('INDEX_NAME', $name)->exists();
    }
};
