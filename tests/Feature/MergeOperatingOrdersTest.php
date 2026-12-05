<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MergeOperatingOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->actingAs(User::where('email', 'admin@alraya.com')->firstOrFail());
        // Reproduce a live database where the duplicates made the migration skip the index.
        Schema::table('operating_orders', fn ($t) => $t->dropUnique('operating_orders_ship_order_unique'));
    }

    private function id(string $table, array $row): int
    {
        return DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function order(string $number): int
    {
        return $this->id('ship_order_data', ['order_number' => $number, 'order_type' => 'import', 'noloans' => 0, 'transfers_count' => 10]);
    }

    private function operating(int $orderId, array $details = []): int
    {
        return $this->id('operating_orders', ['ship_order_data_id' => $orderId] + $details);
    }

    private function bill(int $orderId, int $operatingId, string $number): void
    {
        $this->id('policies', ['ship_order_data_id' => $orderId, 'operating_order_id' => $operatingId, 'policy_number' => $number, 'policy_type' => false]);
    }

    public function test_preview_changes_nothing_and_apply_merges_everything(): void
    {
        // Like ORD-…-0228: torrents on one operating order, the bills on the other.
        $a = $this->order('ORD-A');
        $a1 = $this->operating($a, ['is_torrents' => true, 'torrents_image' => 'torrents.jpg', 'pull_torrents_date' => '2026-10-20 10:00:00']);
        $a2 = $this->operating($a, ['is_operating_order' => true, 'cause_note' => 'kept note']);
        $booking = $this->id('ship_bookings', ['ship_order_data_id' => $a, 'booking_number' => 'BK-A']);
        $containers = collect(range(1, 3))->map(fn ($i) => $this->id('ship_containers_details', ['booking_id' => $booking, 'container_number' => "C{$i}"]));
        $containers->each(fn ($c) => $this->id('torrent_containers', ['operating_order_id' => $a1, 'container_id' => $c, 'torrent_number' => 'T']));
        $this->bill($a, $a2, 'BL-1');
        $this->bill($a, $a2, 'BL-2');

        // Like ORD-…-0305: three copies, the same car and driver on each, the bill on the last.
        $b = $this->order('ORD-B');
        $vehicle = $this->id('vehicles', ['vehicle_number' => 'V1']);
        $driver = $this->id('drivers', ['driver_name' => 'D', 'phone_number' => '1', 'identification_number' => '1', 'license_number' => '1']);
        $copies = collect(range(1, 3))->map(fn () => $this->operating($b));
        foreach ($copies as $copy) {
            $this->id('operating_order_vehicles', ['operating_order_id' => $copy, 'vehicle_id' => $vehicle]);
            $this->id('operating_order_drivers', ['operating_order_id' => $copy, 'driver_id' => $driver]);
        }
        $this->bill($b, $copies[2], 'BL-3');

        // Like ORD-…-0245: the earlier copy says "torrents" but has no torrent containers,
        // the later one (with the bill) says no: the later answer is kept.
        $d = $this->order('ORD-D');
        $this->operating($d, ['is_torrents' => true, 'operating_order_location' => 'M S C']);
        $d2 = $this->operating($d, ['is_torrents' => false, 'operating_order_location' => 'سحب ميسكو']);
        $this->bill($d, $d2, 'BL-4');

        // An order without duplicates is left alone.
        $c = $this->order('ORD-C');
        $c1 = $this->operating($c);

        $before = DB::table('operating_orders')->count();
        $this->artisan('operating-orders:merge-duplicates')->expectsOutputToContain('Preview only')->assertSuccessful();
        $this->assertSame($before, DB::table('operating_orders')->count());

        $this->artisan('operating-orders:merge-duplicates --apply')->expectsOutputToContain('Rule active')->assertSuccessful();

        // Order A: one operating order (the one with the bills) holding everything.
        $this->assertSame([$a2], DB::table('operating_orders')->where('ship_order_data_id', $a)->pluck('id')->all());
        $this->assertSame(2, DB::table('policies')->where('operating_order_id', $a2)->count());
        $this->assertSame(3, DB::table('torrent_containers')->where('operating_order_id', $a2)->count());
        $kept = DB::table('operating_orders')->find($a2);
        $this->assertTrue((bool) $kept->is_torrents);
        $this->assertSame('torrents.jpg', $kept->torrents_image);
        $this->assertSame('kept note', $kept->cause_note);

        // Order B: one operating order, the car and driver once, the bill kept.
        $this->assertSame([$copies[2]], DB::table('operating_orders')->where('ship_order_data_id', $b)->pluck('id')->all());
        $this->assertSame(1, DB::table('operating_order_vehicles')->where('operating_order_id', $copies[2])->count());
        $this->assertSame(1, DB::table('operating_order_drivers')->where('operating_order_id', $copies[2])->count());
        $this->assertSame(1, DB::table('policies')->where('operating_order_id', $copies[2])->count());

        $kept = DB::table('operating_orders')->where('ship_order_data_id', $d)->sole();
        $this->assertSame($d2, $kept->id);
        $this->assertFalse((bool) $kept->is_torrents);
        $this->assertSame('سحب ميسكو', $kept->operating_order_location);

        $this->assertSame([$c1], DB::table('operating_orders')->where('ship_order_data_id', $c)->pluck('id')->all());
        $this->assertSame(4, DB::table('policies')->count(), 'no bill lost');

        // The rule is now enforced, and running again is harmless.
        $this->assertTrue(collect(DB::select("PRAGMA index_list('operating_orders')"))->contains('name', 'operating_orders_ship_order_unique'));
        $this->artisan('operating-orders:merge-duplicates --apply')->expectsOutputToContain('No ship order has more than one')->assertSuccessful();
    }

    public function test_saving_twice_returns_the_existing_operating_order(): void
    {
        Schema::table('operating_orders', fn ($t) => $t->unique('ship_order_data_id', 'operating_orders_ship_order_unique'));
        $treasury = DB::table('treasuries')->insertGetId(['name' => 'T', 'balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $order = $this->order('ORD-TWICE');
        DB::table('order_treasury')->insert(['ship_order_data_id' => $order, 'treasury_id' => $treasury]);

        $first = $this->postJson('/api/operating-orders', ['ship_order_data_id' => $order, 'is_operating_order' => true])->assertCreated()->json('data.id');
        $this->postJson('/api/operating-orders', ['ship_order_data_id' => $order, 'is_operating_order' => true])
            ->assertOk()->assertJsonPath('already_exists', true)->assertJsonPath('data.id', $first);

        $this->assertSame(1, DB::table('operating_orders')->where('ship_order_data_id', $order)->count());
    }
}
