<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Destination;
use App\Models\Drivers;
use App\Models\OperatingOrder;
use App\Models\OperatingOrderDriver;
use App\Models\OperatingOrderVehicle;
use App\Models\Policy;
use App\Models\ShipLineClient;
use App\Models\ShipOrderData;
use App\Models\ShippingLine;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ListingSearchPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Keep this feature test isolated from the application's configured database.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        Artisan::call('migrate', ['--force' => true]);

        $user = User::create([
            'full_name' => 'Test Admin',
            'user_name' => 'listing-test-admin',
            'email' => 'listing-test@example.test',
            'password' => 'password',
            'phone_number' => '01000000000',
        ]);
        Role::findOrCreate('admin', 'web');
        $user->assignRole('admin');
        $this->actingAs($user);
    }

    public function test_search_and_pagination_preserve_response_shapes(): void
    {
        $client = Client::create(['client_name' => 'Acme Shipping']);
        $shippingLine = ShippingLine::create(['shipping_line_name' => 'Test Line']);
        $destination = Destination::create(['destination_name' => 'Test Port']);
        $driver = Drivers::create([
            'driver_name' => 'Ahmed Driver',
            'phone_number' => '01000000001',
            'identification_number' => '12345678901234',
            'license_number' => 'LICENSE-1',
        ]);
        $vehicle = Vehicle::create(['vehicle_number' => 'TRUCK-42']);

        foreach (['ORD-ALPHA', 'ORD-BETA'] as $number) {
            $order = ShipOrderData::create([
                'order_number' => $number,
                'order_type' => 'import',
                'noloans' => 100,
            ]);
            if ($number === 'ORD-ALPHA') {
                ShipLineClient::create([
                    'ship_order_data_id' => $order->id,
                    'client_id' => $client->id,
                    'shipping_line_id' => $shippingLine->id,
                    'destination_id' => $destination->id,
                ]);
            }

            $operatingOrder = OperatingOrder::create(['ship_order_data_id' => $order->id]);
            $policy = Policy::create([
                'ship_order_data_id' => $order->id,
                'operating_order_id' => $operatingOrder->id,
            ]);

            if ($number === 'ORD-ALPHA') {
                OperatingOrderDriver::create([
                    'operating_order_id' => $operatingOrder->id,
                    'driver_id' => $driver->id,
                ]);
                OperatingOrderVehicle::create([
                    'operating_order_id' => $operatingOrder->id,
                    'vehicle_id' => $vehicle->id,
                ]);
                VehicleDriverAssignment::create([
                    'policy_id' => $policy->id,
                    'driver_id' => $driver->id,
                    'vehicle_id' => $vehicle->id,
                ]);
            }
        }

        $this->getJson('/api/operating-orders?search=TRUCK-42&per_page=1')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/policies?search=Ahmed%20Driver&per_page=1')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/ship-order-data?search=Acme%20Shipping')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonCount(1, 'data.data');

        $response = $this->withHeaders(['Origin' => 'https://example.test'])
            ->getJson('/api/reports/vehicle-statements?search=ORD&per_page=1&page=2')
            ->assertOk()
            ->assertHeader('X-Current-Page', '2')
            ->assertHeader('X-Total-Count', '2')
            ->assertHeader('Access-Control-Expose-Headers', 'X-Current-Page, X-Last-Page, X-Per-Page, X-Total-Count')
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.from', 2)
            ->assertJsonPath('pagination.to', 2)
            ->assertJsonPath('totals.total_noloan', 200)
            ->assertJsonCount(1, 'data');

        $this->assertSame(['success', 'data', 'pagination', 'totals'], array_keys($response->json()));

        $this->getJson('/api/reports/vehicle-statements?search=TRUCK-42')
            ->assertOk()
            ->assertHeader('X-Total-Count', '1')
            ->assertJsonCount(1, 'data');
    }

    public function test_vehicle_statement_totals_are_policy_based_and_partition_by_clearance_state(): void
    {
        $mixedOrder = ShipOrderData::create([
            'order_number' => 'ORD-MIXED',
            'order_type' => 'import',
            'noloans' => 100,
        ]);
        $mixedOperatingOrder = OperatingOrder::create([
            'ship_order_data_id' => $mixedOrder->id,
        ]);

        Policy::create([
            'ship_order_data_id' => $mixedOrder->id,
            'operating_order_id' => $mixedOperatingOrder->id,
            'policy_number' => 'BL-CLEARED',
            'covenant_amount' => 30,
            'clearance_date' => '2026-09-01',
        ]);
        Policy::create([
            'ship_order_data_id' => $mixedOrder->id,
            'operating_order_id' => $mixedOperatingOrder->id,
            'policy_number' => 'BL-UNCLEARED-MIXED',
            'covenant_amount' => 70,
        ]);

        $unclearedOrder = ShipOrderData::create([
            'order_number' => 'ORD-UNCLEARED',
            'order_type' => 'import',
            'noloans' => 200,
        ]);
        $unclearedOperatingOrder = OperatingOrder::create([
            'ship_order_data_id' => $unclearedOrder->id,
        ]);
        Policy::create([
            'ship_order_data_id' => $unclearedOrder->id,
            'operating_order_id' => $unclearedOperatingOrder->id,
            'policy_number' => 'BL-UNCLEARED',
            'covenant_amount' => 50,
        ]);

        // A ship order without a policy is not part of a vehicle statement.
        ShipOrderData::create([
            'order_number' => 'ORD-WITHOUT-POLICY',
            'order_type' => 'import',
            'noloans' => 999,
        ]);

        $all = $this->getJson('/api/reports/vehicle-statements')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('totals.total_noloan', 400)
            ->assertJsonPath('totals.total_covenant_amount', 150)
            ->assertJsonPath('totals.total_driver_extras', 0)
            ->assertJsonPath('totals.net_amount', 250);

        $cleared = $this->getJson('/api/reports/vehicle-statements?is_cleared=true')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('totals.total_noloan', 100)
            ->assertJsonPath('totals.total_covenant_amount', 30)
            ->assertJsonPath('totals.total_driver_extras', 0)
            ->assertJsonPath('totals.net_amount', 70);

        $uncleared = $this->getJson('/api/reports/vehicle-statements?is_cleared=false')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('totals.total_noloan', 300)
            ->assertJsonPath('totals.total_covenant_amount', 120)
            ->assertJsonPath('totals.total_driver_extras', 0)
            ->assertJsonPath('totals.net_amount', 180);

        foreach (['total_noloan', 'total_covenant_amount', 'total_driver_extras', 'net_amount'] as $total) {
            $this->assertSame(
                $all->json("totals.{$total}"),
                $cleared->json("totals.{$total}") + $uncleared->json("totals.{$total}"),
                "The {$total} total should reconcile across clearance states."
            );
        }
    }

    public function test_booking_and_inbound_bill_search_treasury_and_vehicle_type_filter(): void
    {
        $treasury = \App\Models\Treasury::create(['name' => 'خزنة الميناء', 'balance' => '0.00']);
        $officeCar = Vehicle::create(['vehicle_number' => 'OFFICE-1', 'type' => 'office']);
        $privateCar = Vehicle::create(['vehicle_number' => 'PRIVATE-1', 'type' => 'private']);
        $driver = Drivers::create(['driver_name' => 'Driver', 'phone_number' => '01000000002',
            'identification_number' => '12345678901235', 'license_number' => 'LICENSE-2']);

        $orders = [];
        foreach (['EXP-1' => $officeCar, 'IMP-1' => $privateCar] as $number => $car) {
            $order = ShipOrderData::create(['order_number' => $number, 'order_type' => 'import', 'noloans' => 100]);
            $order->treasuries()->attach($treasury);
            $operatingOrder = OperatingOrder::create(['ship_order_data_id' => $order->id]);
            $policy = Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingOrder->id]);
            VehicleDriverAssignment::create(['policy_id' => $policy->id, 'driver_id' => $driver->id, 'vehicle_id' => $car->id]);
            $orders[$number] = $order;
        }
        \App\Models\ShipBooking::create(['ship_order_data_id' => $orders['EXP-1']->id, 'booking_number' => 'BK-777']);
        \App\Models\ShipPolicy::create(['ship_order_data_id' => $orders['IMP-1']->id, 'policy_number' => 'BL-888']);

        // Executed matters / work orders: search and returned booking, bill and treasury.
        $this->getJson('/api/operating-orders?search=BK-777')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ship_order_data.ship_bookings.0.booking_number', 'BK-777')
            ->assertJsonPath('data.0.ship_order_data.treasuries.0.name', 'خزنة الميناء');
        $this->getJson('/api/operating-orders?search=BL-888')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ship_order_data.ship_policies.0.policy_number', 'BL-888');

        // Torrents and vehicles reports: permit, booking or inbound bill number.
        foreach (['torrents', 'vehicle'] as $report) {
            $this->getJson("/api/reports/{$report}/BK-777")->assertOk()
                ->assertJsonCount(1, 'ship_orders_data')
                ->assertJsonPath('ship_orders_data.0.order_number', 'EXP-1');
            $this->getJson("/api/reports/{$report}/BL-888")->assertOk()
                ->assertJsonPath('ship_orders_data.0.order_number', 'IMP-1');
            $this->getJson("/api/reports/{$report}/IMP-1")->assertOk()
                ->assertJsonPath('ship_orders_data.0.order_number', 'IMP-1');
            $this->getJson("/api/reports/{$report}/NOPE")->assertNotFound();
        }

        // Car account statement: office vs private filter.
        $this->getJson('/api/reports/vehicle-statements?vehicle_type=office')->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.order_number', 'EXP-1');
        $this->getJson('/api/reports/vehicle-statements?vehicle_type=private')->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.order_number', 'IMP-1');
        $this->getJson('/api/reports/vehicle-statements')->assertOk()
            ->assertJsonPath('pagination.total', 2);
    }

    public function test_vehicle_statement_office_filter_only_returns_matching_cars_and_totals(): void
    {
        $driver = Drivers::create(['driver_name' => 'Driver', 'phone_number' => '01000000003',
            'identification_number' => '12345678901236', 'license_number' => 'LICENSE-3']);
        $alpha = Vehicle::create(['vehicle_number' => 'ALPHA-1', 'type' => 'office', 'office_name' => 'مكتب ألفا']);
        $beta = Vehicle::create(['vehicle_number' => 'BETA-1', 'type' => 'office', 'office_name' => 'مكتب بيتا']);
        $private = Vehicle::create(['vehicle_number' => 'PRIV-1', 'type' => 'private']);

        $order = ShipOrderData::create(['order_number' => 'MIXED', 'order_type' => 'import', 'noloans' => 100]);
        $operatingOrder = OperatingOrder::create(['ship_order_data_id' => $order->id]);
        // One policy with an office car and a private car, one with another office's car.
        $mixed = Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingOrder->id]);
        // Bills with two cars exist only in older data; there the one-car index was skipped
        // by its migration, so drop it here to reproduce such a database.
        \Illuminate\Support\Facades\Schema::table('vehicle_driver_assignments', fn ($t) => $t->dropUnique('vehicle_driver_assignments_policy_unique'));
        $alphaAssignment = VehicleDriverAssignment::create(['policy_id' => $mixed->id, 'driver_id' => $driver->id, 'vehicle_id' => $alpha->id]);
        $privateAssignment = VehicleDriverAssignment::create(['policy_id' => $mixed->id, 'driver_id' => $driver->id, 'vehicle_id' => $private->id]);
        $betaPolicy = Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingOrder->id]);
        VehicleDriverAssignment::create(['policy_id' => $betaPolicy->id, 'driver_id' => $driver->id, 'vehicle_id' => $beta->id]);
        \App\Models\DriverExtra::create(['vehicle_driver_assignment_id' => $alphaAssignment->id, 'extra_type' => 'driver_tip', 'extra_amount' => 10]);
        \App\Models\DriverExtra::create(['vehicle_driver_assignment_id' => $privateAssignment->id, 'extra_type' => 'driver_tip', 'extra_amount' => 25]);

        // Office (any): both policies, but the private car on the mixed policy is not loaded.
        $office = $this->getJson('/api/reports/vehicle-statements?vehicle_type=office')->assertOk()
            ->assertJsonPath('totals.total_driver_extras', 10);
        $policies = collect($office->json('data.0.policies'))->keyBy('id');
        $this->assertCount(2, $policies);
        // Policy::vehicleDriverAssignments is hasOne: one car per policy, the one matching the filter.
        $this->assertSame('ALPHA-1', $policies[$mixed->id]['vehicle_driver_assignments']['vehicle']['vehicle_number']);
        $this->assertSame(1, $policies[$mixed->id]['other_vehicles_count']);
        $this->assertSame(0, $policies[$betaPolicy->id]['other_vehicles_count']);

        // A single office.
        $beta = $this->getJson('/api/reports/vehicle-statements?vehicle_type=office&office_name='.urlencode('مكتب بيتا'))->assertOk()
            ->assertJsonPath('totals.total_driver_extras', 0);
        $this->assertSame([$betaPolicy->id], collect($beta->json('data.0.policies'))->pluck('id')->all());

        // office_name is ignored unless the type is "office"; the private filter shows the private car.
        $private = $this->getJson('/api/reports/vehicle-statements?vehicle_type=private&office_name='.urlencode('مكتب بيتا'))->assertOk()
            ->assertJsonPath('totals.total_driver_extras', 25)
            ->assertJsonPath('data.0.policies.0.other_vehicles_count', 1);
        $this->assertSame('PRIV-1', $private->json('data.0.policies.0.vehicle_driver_assignments.vehicle.vehicle_number'));

        // Without a car type filter nothing is flagged (existing behaviour is unchanged).
        $all = $this->getJson('/api/reports/vehicle-statements')->assertOk();
        $this->assertSame([0, 0], collect($all->json('data.0.policies'))->pluck('other_vehicles_count')->all());
    }
}
