<?php

namespace Tests\Feature;

use App\Models\DriverExtra;
use App\Models\Drivers;
use App\Models\Policy;
use App\Models\ShipOrderData;
use App\Models\TransportReceipt;
use App\Models\Treasury;
use App\Models\TreasuryDeduction;
use App\Models\TreasuryShiftHandle;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Long lists are paged and searched on the server. Requests without ?page keep the
 * old response, so an app version deployed before this change keeps working.
 */
class ListPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Treasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->admin = User::where('email', 'admin@alraya.com')->firstOrFail();
        $this->actingAs($this->admin);
        $this->treasury = Treasury::create(['name' => 'Branch', 'balance' => '10000.00']);
    }

    /** A bill with one car and driver, without going through the API (fixture only). */
    private function bill(int $i): VehicleDriverAssignment
    {
        $order = ShipOrderData::create(['order_number' => "ORD-LIST-{$i}", 'order_type' => 'import', 'noloans' => 0, 'transfers_count' => 5]);
        $order->treasuries()->attach($this->treasury);
        $operatingId = DB::table('operating_orders')->insertGetId(['ship_order_data_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        $policy = Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingId, 'policy_type' => false, 'covenant_amount' => 0]);

        return VehicleDriverAssignment::create([
            'policy_id' => $policy->id,
            'vehicle_id' => Vehicle::create(['vehicle_number' => "CAR-{$i}"])->id,
            'driver_id' => Drivers::create(['driver_name' => "سائق {$i}", 'phone_number' => "p{$i}", 'identification_number' => "i{$i}", 'license_number' => "l{$i}"])->id,
        ]);
    }

    private function receipt(VehicleDriverAssignment $assignment): TransportReceipt
    {
        return TransportReceipt::create(['ship_order_id' => $assignment->policy->ship_order_data_id, 'policy_id' => $assignment->policy_id,
            'treasury_id' => $this->treasury->id, 'port_receipts' => 10]);
    }

    public function test_transport_receipts_are_paged_newest_first_and_searched_on_the_server(): void
    {
        $assignments = collect(range(1, 5))->map(fn ($i) => $this->bill($i));
        $receipts = $assignments->map(fn ($a) => $this->receipt($a));

        // Old app: same response as before.
        $this->getJson('/api/transport-receipts')->assertOk()->assertJsonCount(5, 'data')->assertJsonMissingPath('meta');

        $this->getJson('/api/transport-receipts?page=1&per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $receipts->last()->id)
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.last_page', 3);
        $this->getJson('/api/transport-receipts?page=1&per_page=100000')->assertJsonPath('meta.per_page', 100);

        foreach (['CAR-3', 'سائق 3', 'ORD-LIST-3', $assignments[2]->policy->policy_number, (string) $receipts[2]->id] as $search) {
            $this->getJson('/api/transport-receipts?page=1&search='.urlencode($search))->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $receipts[2]->id);
        }
        // % in a search is a literal character, not "match everything".
        $this->getJson('/api/transport-receipts?page=1&search=%25')->assertJsonPath('meta.total', 0);
    }

    public function test_driver_additions_are_paged_by_car_and_keep_each_group_whole(): void
    {
        $assignments = collect(range(1, 3))->map(fn ($i) => $this->bill($i));
        foreach ($assignments as $assignment) {
            DriverExtra::create(['vehicle_driver_assignment_id' => $assignment->id, 'extra_amount' => 10, 'extra_type' => 'overnight']);
            DriverExtra::create(['vehicle_driver_assignment_id' => $assignment->id, 'extra_amount' => 20, 'extra_type' => 'tips']);
        }

        $this->getJson('/api/driver-extras')->assertOk()->assertJsonCount(6);

        $first = $this->getJson('/api/driver-extras?page=1&per_page=2')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2)->json('data');
        $this->assertCount(4, $first, 'two cars with both of their additions');
        $this->assertSame([$assignments[2]->id, $assignments[1]->id], collect($first)->pluck('vehicle_driver_assignment_id')->unique()->values()->all());

        $this->getJson('/api/driver-extras?page=2&per_page=2')->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.vehicle_driver_assignment_id', $assignments[0]->id);

        $this->getJson('/api/driver-extras?page=1&search='.urlencode('سائق 2'))
            ->assertJsonPath('meta.total', 1)->assertJsonCount(2, 'data');
        // The app turns Arabic type labels into the stored keys.
        $this->getJson('/api/driver-extras?page=1&search='.urlencode('مبيت').'&extra_types=overnight')
            ->assertJsonPath('meta.total', 3)->assertJsonCount(3, 'data');
    }

    public function test_treasury_details_can_skip_or_limit_the_history(): void
    {
        $add = function (string $when, string $amount) {
            $row = TreasuryDeduction::create(['treasury_id' => $this->treasury->id, 'user_id' => $this->admin->id,
                'amount' => $amount, 'type' => 'اخري', 'reason' => $when]);
            DB::table('treasury_deductions')->where('id', $row->id)->update(['created_at' => $when]);
        };
        $add('2026-11-01 10:00:00', '1.00');
        $add('2026-11-20 10:00:00', '2.00');
        $add('2026-11-30 22:30:00', '3.00'); // 00:30 on 1 Dec in Cairo
        TreasuryShiftHandle::create(['treasury_id' => $this->treasury->id, 'user_id' => $this->admin->id, 'amount' => 0, 'action' => 'open']);

        // Old app: everything, as before.
        $this->getJson('/api/treasuries/'.$this->treasury->id)->assertOk()->assertJsonCount(3, 'deductions');

        // Main treasury page: balance only, plus the current shift.
        $this->getJson('/api/treasuries/'.$this->treasury->id.'?summary=1')->assertOk()
            ->assertJsonMissingPath('deductions')
            ->assertJsonPath('last_shift.action', 'open');

        // 1 Dec local: the server widens by a day so the 22:30 UTC row reaches the app,
        // which then trims to local dates. The 1 and 20 Nov rows are not sent.
        $reasons = collect($this->getJson('/api/treasuries/'.$this->treasury->id
            .'?deductions_from=2026-12-01&deductions_to=2026-12-01&transactions_from=2026-12-01&transactions_to=2026-12-01&shifts_from=2026-12-01&shifts_to=2026-12-01')
            ->assertOk()->json('deductions'))->pluck('reason');
        $this->assertSame(['2026-11-30 22:30:00'], $reasons->all());
    }
}
