<?php

namespace Tests\Feature;

use App\Models\Drivers;
use App\Models\Office;
use App\Models\Policy;
use App\Models\ShipOrderData;
use App\Models\TransportReceipt;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchemaRulesTest extends TestCase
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
        $this->treasury = Treasury::create(['name' => 'Branch', 'balance' => '1000.00']);
    }

    private function bill(string $suffix = '1'): Policy
    {
        $order = ShipOrderData::create(['order_number' => "ORD-S-{$suffix}", 'order_type' => 'import', 'noloans' => 0, 'transfers_count' => 5]);
        $order->treasuries()->attach($this->treasury);
        $operatingId = DB::table('operating_orders')->insertGetId(['ship_order_data_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);

        return Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingId, 'policy_type' => false, 'covenant_amount' => 0]);
    }

    private function car(string $suffix): array
    {
        return [
            Vehicle::create(['vehicle_number' => "CAR-{$suffix}"])->id,
            Drivers::create(['driver_name' => "D{$suffix}", 'phone_number' => "p{$suffix}", 'identification_number' => "i{$suffix}", 'license_number' => "l{$suffix}"])->id,
        ];
    }

    public function test_a_bill_can_have_only_one_car(): void
    {
        $policy = $this->bill();
        [$vehicle, $driver] = $this->car('1');
        VehicleDriverAssignment::create(['policy_id' => $policy->id, 'vehicle_id' => $vehicle, 'driver_id' => $driver]);

        [$vehicle2, $driver2] = $this->car('2');
        $this->expectException(UniqueConstraintViolationException::class);
        VehicleDriverAssignment::create(['policy_id' => $policy->id, 'vehicle_id' => $vehicle2, 'driver_id' => $driver2]);
    }

    public function test_the_api_refuses_two_cars_on_a_new_bill(): void
    {
        $policy = $this->bill('A');
        [$v1, $d1] = $this->car('A1');
        [$v2, $d2] = $this->car('A2');
        $this->postJson('/api/policies', [
            'ship_order_data_id' => $policy->ship_order_data_id, 'operating_order_id' => $policy->operating_order_id,
            'vehicle_driver_assignments' => [
                ['vehicle_id' => $v1, 'driver_id' => $d1], ['vehicle_id' => $v2, 'driver_id' => $d2],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('vehicle_driver_assignments');
    }

    public function test_a_bill_can_have_only_one_active_receipt_but_cancelled_ones_do_not_count(): void
    {
        $policy = $this->bill();
        $receipt = fn () => TransportReceipt::create(['ship_order_id' => $policy->ship_order_data_id, 'policy_id' => $policy->id,
            'treasury_id' => $this->treasury->id, 'port_receipts' => 10]);

        $first = $receipt();
        $first->update(['cancelled_at' => now()]);
        $second = $receipt(); // allowed: the first one is cancelled
        $this->assertSame($policy->id, (int) $second->fresh()->active_policy_id);
        $this->assertNull($first->fresh()->active_policy_id);

        $this->expectException(UniqueConstraintViolationException::class);
        $receipt();
    }

    public function test_settlement_records_who_and_when_and_old_data_is_filled_in(): void
    {
        $policy = $this->bill();
        [$vehicle, $driver] = $this->car('1');
        VehicleDriverAssignment::create(['policy_id' => $policy->id, 'vehicle_id' => $vehicle, 'driver_id' => $driver]);

        $this->postJson('/api/reports/vehicle-statements/clearance', ['clear_ids' => [$policy->id], 'treasury_id' => $this->treasury->id])->assertOk();
        $policy->refresh();
        $this->assertSame($this->admin->id, $policy->settled_by_id);
        $this->assertNotNull($policy->settled_at);
        $this->assertSame($this->admin->id, (int) $policy->getAttributes()['settled_user'], 'old column still written');

        // A bill settled before this change gets its values from settled_user / clearance_date.
        $old = $this->bill('OLD');
        DB::table('policies')->where('id', $old->id)->update(['settled' => true, 'settled_user' => $this->admin->id,
            'clearance_date' => '2026-10-01', 'settled_by_id' => null, 'settled_at' => null]);
        $migration = require base_path('database/migrations/2026_12_05_000002_add_settled_by_and_settled_at_to_policies.php');
        $migration->up();
        $migration->up();
        $row = DB::table('policies')->where('id', $old->id)->first();
        $this->assertSame($this->admin->id, (int) $row->settled_by_id);
        $this->assertStringStartsWith('2026-10-01', (string) $row->settled_at);
    }

    public function test_office_names_are_stored_once_and_suggested(): void
    {
        $this->postJson('/api/vehicles', ['vehicle_number' => 'O-1', 'badge_number' => 'b', 'type' => 'office', 'office_name' => '  مكتب   النور '])
            ->assertCreated()->assertJsonPath('data.office_name', 'مكتب النور');
        $this->postJson('/api/vehicles', ['vehicle_number' => 'O-2', 'badge_number' => 'b', 'type' => 'office', 'office_name' => 'مكتب النور'])
            ->assertCreated();
        $this->assertSame(1, Office::count());
        $this->assertSame(2, Office::first()->vehicles()->count());

        // Switching a car to private removes its office.
        $id = Vehicle::where('vehicle_number', 'O-2')->value('id');
        $this->putJson("/api/vehicles/{$id}", ['type' => 'private'])->assertOk();
        $this->assertNull(Vehicle::find($id)->office_id);
        $this->assertNull(Vehicle::find($id)->office_name);

        $this->getJson('/api/offices')->assertOk()->assertExactJson(['مكتب النور']);
    }

    public function test_existing_office_names_are_linked_by_the_migration(): void
    {
        foreach (['مكتب الأمل', ' مكتب  الأمل', 'مكتب السلام'] as $i => $name) {
            DB::table('vehicles')->insert(['vehicle_number' => "L{$i}", 'type' => 'office', 'office_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('vehicles')->update(['office_id' => null]);
        DB::table('offices')->delete();

        $migration = require base_path('database/migrations/2026_12_05_000003_create_offices_table.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['مكتب الأمل', 'مكتب السلام'], Office::orderBy('id')->pluck('name')->all());
        $this->assertSame(0, DB::table('vehicles')->whereNotNull('office_name')->whereNull('office_id')->count());
        $this->assertSame(' مكتب  الأمل', DB::table('vehicles')->where('vehicle_number', 'L1')->value('office_name'), 'names are not rewritten');
    }

    public function test_bill_dates_report_is_read_only(): void
    {
        $policy = $this->bill();
        // Written directly: a model fresh from create() trips the old settled_user column/relation clash.
        DB::table('policies')->where('id', $policy->id)->update(['policy_aging_date' => '2026-11-03', 'policy_loading_date' => '3 أيام']);

        $this->artisan('bills:date-report')->expectsOutputToContain('YYYY-MM-DD')->expectsOutputToContain('other text')->assertSuccessful();
        $this->assertSame('3 أيام', $policy->fresh()->policy_loading_date);
    }
}
