<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Some ship orders got two or three operating orders (a double click on "save"), and
 * their bills, cars, drivers and torrent containers ended up split between them.
 *
 * For each such order this keeps one operating order (the one holding the bills) and
 * moves everything from the others onto it. A car, driver or container present on
 * both is kept once. Empty details of the kept operating order (images, notes, torrent
 * dates…) are filled from the others; when both have a different value the kept one
 * wins and the difference is reported. The emptied duplicates are then deleted, and
 * the "one operating order per order" index is added.
 *
 * Without --apply it only prints the plan and changes nothing. With --apply everything
 * runs in one transaction: either all orders are merged or nothing changes.
 * No money, treasury or receipt data is touched.
 */
class MergeDuplicateOperatingOrders extends Command
{
    protected $signature = 'operating-orders:merge-duplicates {--apply : Merge for real (default: preview only)}';

    protected $description = 'Merge duplicate operating orders of the same ship order (preview unless --apply).';

    /** Details copied from a duplicate when the kept operating order has none. */
    private const DETAIL_COLUMNS = [
        'is_operating_order', 'cause_note', 'operating_order_image', 'operating_order_location',
        'operating_order_mail_image', 'is_torrents', 'torrents_cause_note', 'torrents_image',
        'pull_torrents_date', 'load_torrents_date', 'release_and_assignment_image',
        'release_and_assignment_requirements',
    ];

    private const BOOLEAN_COLUMNS = ['is_operating_order', 'is_torrents'];

    public function handle(): int
    {
        $orderIds = DB::table('operating_orders')->select('ship_order_data_id')
            ->groupBy('ship_order_data_id')->havingRaw('COUNT(*) > 1')
            ->orderBy('ship_order_data_id')->pluck('ship_order_data_id');

        if ($orderIds->isEmpty()) {
            $this->info('No ship order has more than one operating order.');
            $this->addUniqueIndex();

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Merging duplicate operating orders…' : 'PREVIEW: nothing will be changed. Run again with --apply to merge.');

        $merge = function () use ($orderIds) {
            foreach ($orderIds as $orderId) {
                $this->mergeOrder((int) $orderId);
            }
        };

        if ($apply) {
            DB::transaction($merge);
            $this->addUniqueIndex();
            $this->info("Merged {$orderIds->count()} order(s).");
        } else {
            // Preview: run the same steps and undo them, so the plan shown is exactly what --apply does.
            DB::beginTransaction();
            try {
                $merge();
            } finally {
                DB::rollBack();
            }
            $this->warn('Preview only: no data was changed.');
        }

        return self::SUCCESS;
    }

    private function mergeOrder(int $orderId): void
    {
        $operating = DB::table('operating_orders')->where('ship_order_data_id', $orderId)->orderBy('id')->lockForUpdate()->get();
        $count = fn (string $table, int $id) => DB::table($table)->where('operating_order_id', $id)->count();

        // Keep the one with the most bills, then the most content, then the oldest.
        $keeper = $operating->sortBy([
            fn ($a, $b) => $count('policies', $b->id) <=> $count('policies', $a->id),
            fn ($a, $b) => $this->contentCount($b->id) <=> $this->contentCount($a->id),
            fn ($a, $b) => $a->id <=> $b->id,
        ])->first();
        $others = $operating->where('id', '!=', $keeper->id);

        $orderNumber = DB::table('ship_order_data')->where('id', $orderId)->value('order_number');
        $this->newLine();
        $this->line("Order {$orderNumber} (#{$orderId}): keep operating order #{$keeper->id}, merge #".$others->pluck('id')->implode(', #'));

        $details = [];
        foreach ($others as $other) {
            $moved = [
                'bills' => DB::table('policies')->where('operating_order_id', $other->id)->update(['operating_order_id' => $keeper->id]),
                'cars' => $this->moveLinks('operating_order_vehicles', 'vehicle_id', $other->id, $keeper->id),
                'drivers' => $this->moveLinks('operating_order_drivers', 'driver_id', $other->id, $keeper->id),
                'torrent containers' => $this->moveLinks('torrent_containers', 'container_id', $other->id, $keeper->id),
            ];
            $this->line("  from #{$other->id}: ".collect($moved)->map(fn ($n, $what) => "{$n} {$what}")->implode(', '));

            foreach (self::DETAIL_COLUMNS as $column) {
                $kept = $details[$column] ?? $keeper->{$column};
                $value = $other->{$column};
                if ($this->isEmpty($value)) {
                    continue;
                }
                // "Has torrents" is copied only together with torrent containers; otherwise the
                // later save's explicit "no torrents" stands.
                if ($column === 'is_torrents' && $moved['torrent containers'] === 0 && $this->isEmpty($kept)) {
                    $this->warn("  is_torrents: kept #{$keeper->id}'s \"no\"; #{$other->id} said yes but had no torrent containers");

                    continue;
                }
                if ($this->isEmpty($kept)) {
                    $details[$column] = $value;
                    $this->line("  filled {$column} from #{$other->id}");
                } elseif (in_array($column, self::BOOLEAN_COLUMNS, true)) {
                    continue; // both "yes": nothing to do
                } elseif ((string) $kept !== (string) $value) {
                    $this->warn("  {$column}: kept #{$keeper->id}'s value; #{$other->id} had a different one: ".mb_substr((string) $value, 0, 80));
                }
            }

            DB::table('operating_orders')->where('id', $other->id)->delete();
        }

        if ($details !== []) {
            DB::table('operating_orders')->where('id', $keeper->id)->update($details + ['updated_at' => now()]);
        }
    }

    /** Move link rows to the kept operating order; a row it already has is dropped instead. Returns rows moved. */
    private function moveLinks(string $table, string $column, int $fromId, int $toId): int
    {
        $existing = DB::table($table)->where('operating_order_id', $toId)->pluck($column)->all();
        $duplicates = DB::table($table)->where('operating_order_id', $fromId)->whereIn($column, $existing)->delete();
        $moved = DB::table($table)->where('operating_order_id', $fromId)->update(['operating_order_id' => $toId]);
        if ($duplicates > 0) {
            $this->line("    {$duplicates} {$table} row(s) were already on the kept one");
        }

        return $moved;
    }

    private function contentCount(int $id): int
    {
        return DB::table('operating_order_vehicles')->where('operating_order_id', $id)->count()
            + DB::table('operating_order_drivers')->where('operating_order_id', $id)->count()
            + DB::table('torrent_containers')->where('operating_order_id', $id)->count();
    }

    private function isEmpty($value): bool
    {
        return $value === null || $value === '' || $value === 0 || $value === '0' || $value === false;
    }

    /** Adds the unique index once no duplicates remain (the same migration as before; idempotent). */
    private function addUniqueIndex(): void
    {
        (require database_path('migrations/2026_11_30_000007_add_missing_unique_constraints.php'))->up();

        $exists = DB::getDriverName() === 'sqlite'
            ? collect(DB::select("PRAGMA index_list('operating_orders')"))->contains('name', 'operating_orders_ship_order_unique')
            : DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'operating_orders')->where('INDEX_NAME', 'operating_orders_ship_order_unique')->exists();

        $exists
            ? $this->info('Rule active: one operating order per ship order.')
            : $this->warn('The one-operating-order rule is still not active (see the log).');
    }
}
