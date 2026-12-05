<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Destination;
use App\Models\DriverExtra;
use App\Models\Drivers;
use App\Models\OperatingOrder;
use App\Models\Policy;
use App\Models\ShareLink;
use App\Models\ShipBooking;
use App\Models\ShipContainersDetail;
use App\Models\ShipLineClient;
use App\Models\ShipOrderData;
use App\Models\ShippingLine;
use App\Models\Treasury;
use App\Models\TreasuryDeduction;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers the fixes from the project audit: treasury authorization, refund rows,
 * public share links, and editing bills (policies) without losing driver additions.
 */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Treasury $main;

    private Treasury $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->admin = User::where('email', 'admin@alraya.com')->firstOrFail();
        $this->main = Treasury::create(['name' => 'Main', 'is_main' => true, 'balance' => '1000.00']);
        $this->branch = Treasury::create(['name' => 'Branch', 'balance' => '500.00']);
    }

    private function user(string $name, string $role, array $treasuries = []): User
    {
        $user = User::create(['full_name' => $name, 'user_name' => $name, 'email' => "{$name}@example.test",
            'password' => 'password', 'phone_number' => '01'.str_pad((string) crc32($name), 9, '0')]);
        $user->assignRole($role);
        foreach ($treasuries as $treasury) {
            $user->treasuries()->attach($treasury);
        }

        return $user;
    }

    private function order(string $number, ?Treasury $treasury = null): ShipOrderData
    {
        $order = ShipOrderData::create(['order_number' => $number, 'order_type' => 'import', 'noloans' => 100, 'transfers_count' => 5]);
        $order->treasuries()->attach($treasury ?? $this->branch);
        ShipLineClient::create(['ship_order_data_id' => $order->id,
            'client_id' => Client::create(['client_name' => "Client {$number}"])->id,
            'shipping_line_id' => ShippingLine::create(['shipping_line_name' => 'Line'])->id,
            'destination_id' => Destination::create(['destination_name' => 'Port'])->id]);

        return $order;
    }

    // ---------------------------------------------------------------- treasury

    public function test_money_endpoints_require_permission_and_treasury_membership(): void
    {
        $stranger = $this->user('stranger', 'محاسب');
        $this->actingAs($stranger);
        $this->postJson('/api/treasury/deposit', ['amount' => 10])->assertForbidden();
        $this->postJson('/api/treasury/send', ['amount' => 10, 'receivable_id' => $this->branch->id])->assertForbidden();
        $this->postJson('/api/treasury/deduction', ['treasury_id' => $this->branch->id, 'amount' => 10, 'type' => 'النثريات'])->assertForbidden();
        $this->postJson('/api/treasury/shift-handle', ['treasury_id' => $this->branch->id, 'action' => 'open'])->assertForbidden();
        $this->getJson('/api/treasuries/'.$this->branch->id)->assertForbidden();
        $this->assertEquals('1000.00', $this->main->fresh()->balance);
        $this->assertEquals('500.00', $this->branch->fresh()->balance);

        // A member of the branch treasury can record expenses and shifts there.
        $cashier = $this->user('cashier', 'محاسب', [$this->branch]);
        $this->actingAs($cashier);
        $this->postJson('/api/treasury/deduction', ['treasury_id' => $this->branch->id, 'amount' => '10.25', 'type' => 'النثريات'])->assertCreated();
        $this->postJson('/api/treasury/shift-handle', ['treasury_id' => $this->branch->id, 'action' => 'open'])->assertCreated();
        $this->postJson('/api/treasury/shift-handle', ['treasury_id' => $this->branch->id, 'action' => 'bogus'])->assertUnprocessable();
        $this->assertEquals('489.75', $this->branch->fresh()->balance);
        // ...but cannot deposit into the main treasury without the permission.
        $this->postJson('/api/treasury/deposit', ['amount' => 10])->assertForbidden();

        // Account managers keep deposit/transfer through the permission alone.
        $manager = $this->user('manager', 'مدير حسابات');
        $this->actingAs($manager);
        $this->postJson('/api/treasury/deposit', ['amount' => '100.10'])->assertCreated();
        $this->postJson('/api/treasury/send', ['amount' => '50.05', 'receivable_id' => $this->branch->id])->assertCreated();
        $this->assertEquals('1050.05', $this->main->fresh()->balance);
        $this->assertEquals('539.80', $this->branch->fresh()->balance);
    }

    public function test_system_rows_cannot_be_created_edited_or_deleted_by_hand(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/api/treasury/deduction', ['treasury_id' => $this->branch->id, 'amount' => 10, 'type' => 'refund'])
            ->assertUnprocessable();

        $refund = TreasuryDeduction::create(['treasury_id' => $this->branch->id, 'user_id' => $this->admin->id,
            'amount' => '40.00', 'type' => 'refund', 'reason' => 'استرداد']);
        $this->postJson('/api/treasury/delete/deduction/'.$refund->id)->assertStatus(409);
        $this->postJson('/api/treasury/update/deduction/'.$refund->id, ['treasury_id' => $this->branch->id, 'amount' => 1, 'type' => 'اخري'])
            ->assertStatus(409);
        $this->assertEquals('500.00', $this->branch->fresh()->balance);
        $this->assertNotNull($refund->fresh());

        // Manual expenses still edit and delete normally.
        $id = $this->postJson('/api/treasury/deduction', ['treasury_id' => $this->branch->id, 'amount' => 20, 'type' => 'اخري'])->json('deduction.id');
        $this->postJson('/api/treasury/update/deduction/'.$id, ['treasury_id' => $this->branch->id, 'amount' => 30, 'type' => 'اخري'])->assertOk();
        $this->assertEquals('470.00', $this->branch->fresh()->balance);
        $this->postJson('/api/treasury/delete/deduction/'.$id)->assertOk();
        $this->assertEquals('500.00', $this->branch->fresh()->balance);
    }

    public function test_treasury_balance_is_not_editable_and_history_blocks_deletion(): void
    {
        $this->actingAs($this->user('acc', 'مدير حسابات', [$this->branch]))
            ->putJson('/api/treasuries/'.$this->branch->id, ['name' => 'X', 'is_main' => false])->assertForbidden();

        $this->actingAs($this->admin);
        $this->putJson('/api/treasuries/'.$this->branch->id, ['name' => 'Renamed', 'is_main' => false, 'balance' => '99999'])->assertOk();
        $this->assertEquals('500.00', $this->branch->fresh()->balance);
        $this->assertSame('Renamed', $this->branch->fresh()->name);

        $this->postJson('/api/treasury/deduction', ['treasury_id' => $this->branch->id, 'amount' => 5, 'type' => 'اخري'])->assertCreated();
        $this->deleteJson('/api/treasuries/'.$this->branch->id)->assertStatus(409);
        $this->assertNotNull($this->branch->fresh());

        $empty = Treasury::create(['name' => 'Empty', 'balance' => 0]);
        $this->deleteJson('/api/treasuries/'.$empty->id)->assertOk();
    }

    // ------------------------------------------------------------- share links

    public function test_share_link_shows_exactly_the_shared_order(): void
    {
        $this->order('ORD-2026-11-30-0001');
        $this->order('ORD-2026-11-30-0002');

        $serial = $this->actingAs($this->admin)
            ->postJson('/api/reports/generate-share-link', ['type' => 'vehicle_report', 'body' => ['number' => 'ORD-2026-11-30-0002', 'extra' => 'x']])
            ->assertOk()->json('serial');

        $this->assertSame(['number' => 'ORD-2026-11-30-0002'], ShareLink::where('serial_number', $serial)->first()->payload());

        // A partial number matching two orders is refused; a unique one is pinned to the full number.
        $this->postJson('/api/reports/generate-share-link', ['type' => 'vehicle_report', 'body' => ['number' => '2026-11-30']])
            ->assertUnprocessable();
        $pinned = $this->postJson('/api/reports/generate-share-link', ['type' => 'torrents_report', 'body' => ['number' => '0001']])
            ->assertOk()->json('serial');
        $this->assertSame('ORD-2026-11-30-0001', ShareLink::where('serial_number', $pinned)->first()->payload()['number']);
        $orders = $this->getJson('/api/reports/share-links/'.$serial)->assertOk()->json('data.ship_orders_data');
        $this->assertCount(1, $orders);
        $this->assertSame('ORD-2026-11-30-0002', $orders[0]['order_number']);
    }

    public function test_share_links_need_a_target_and_respect_the_creator_access(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/reports/generate-share-link', ['type' => 'client_account_statements', 'body' => ['number' => '', 'name' => '']])
            ->assertUnprocessable();
        $this->postJson('/api/reports/generate-share-link', ['type' => 'unknown', 'body' => ['number' => '1']])->assertUnprocessable();

        // A user outside the order's treasury cannot share it.
        $this->order('ORD-SECRET', $this->main);
        $outsider = $this->user('outsider', 'مندوب تشغيل', [$this->branch]);
        $this->actingAs($outsider)
            ->postJson('/api/reports/generate-share-link', ['type' => 'vehicle_report', 'body' => ['number' => 'ORD-SECRET']])
            ->assertUnprocessable();

        // A link whose sender later lost access to the order stops showing it.
        $serial = $this->actingAs($this->admin)
            ->postJson('/api/reports/generate-share-link', ['type' => 'vehicle_report', 'body' => ['number' => 'ORD-SECRET']])
            ->assertOk()->json('serial');
        ShareLink::where('serial_number', $serial)->update(['user_id' => $outsider->id]);
        $this->getJson('/api/reports/share-links/'.$serial)->assertNotFound();
    }

    public function test_expired_and_legacy_share_links(): void
    {
        $this->order('ORD-OLD');
        // Older links stored the body JSON-encoded twice and have no expiry: they keep working.
        $legacy = ShareLink::create(['serial_number' => 'LEGACY0001', 'user_id' => $this->admin->id, 'type' => 'vehicle_report',
            'body' => json_encode(['number' => 'ORD-OLD'])]);
        $this->getJson('/api/reports/share-links/'.$legacy->serial_number)->assertOk()
            ->assertJsonPath('data.ship_orders_data.0.order_number', 'ORD-OLD');

        $legacy->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/reports/share-links/'.$legacy->serial_number)->assertNotFound();
    }

    public function test_client_statement_share_link_filters_by_client_name(): void
    {
        $this->order('ORD-C1');
        $this->order('ORD-C2');
        $serial = $this->actingAs($this->admin)
            ->postJson('/api/reports/generate-share-link', ['type' => 'client_account_statements', 'body' => ['number' => '', 'name' => 'Client ORD-C2']])
            ->assertOk()->json('serial');

        $data = $this->getJson('/api/reports/share-links/'.$serial)->assertOk()->json('data');
        $this->assertStringContainsString('ORD-C2', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('ORD-C1', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------ policy edits

    private function policyWithCar(ShipOrderData $order, string $covenant = '100'): array
    {
        $vehicle = Vehicle::create(['vehicle_number' => 'V-'.uniqid()]);
        $driver = Drivers::create(['driver_name' => 'D', 'phone_number' => uniqid(), 'identification_number' => uniqid(), 'license_number' => uniqid()]);
        $booking = ShipBooking::create(['ship_order_data_id' => $order->id, 'booking_number' => 'B-'.uniqid()]);
        $container = ShipContainersDetail::create(['booking_id' => $booking->id, 'container_number' => 'C-'.uniqid()]);
        $operating = OperatingOrder::firstOrCreate(['ship_order_data_id' => $order->id]);

        $policyId = $this->postJson('/api/policies', [
            'ship_order_data_id' => $order->id, 'operating_order_id' => $operating->id, 'covenant_amount' => $covenant,
            'vehicle_driver_assignments' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'ship_container_ids' => [$container->id]]],
        ])->assertCreated()->json('policy.id');

        return [Policy::findOrFail($policyId), $vehicle, $driver, $container];
    }

    public function test_editing_a_policy_keeps_its_assignment_and_driver_additions(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-EDIT');
        [$policy, $vehicle, $driver, $container] = $this->policyWithCar($order);
        $assignment = $policy->vehicleDriverAssignments()->first();
        $extra = DriverExtra::create(['vehicle_driver_assignment_id' => $assignment->id, 'extra_amount' => 50, 'extra_type' => 'x']);

        $payload = ['vehicle_driver_assignments' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'ship_container_ids' => [$container->id]]]];
        $this->putJson('/api/policies/'.$policy->id, $payload + ['covenant_amount' => 100])->assertOk();

        $this->assertSame($assignment->id, $policy->vehicleDriverAssignments()->first()->id);
        $this->assertNotNull($extra->fresh());

        // Swapping the driver of a car that has additions is refused, with nothing changed.
        $other = Drivers::create(['driver_name' => 'D2', 'phone_number' => 'p2', 'identification_number' => 'i2', 'license_number' => 'l2']);
        $payload['vehicle_driver_assignments'][0]['driver_id'] = $other->id;
        $this->putJson('/api/policies/'.$policy->id, $payload)->assertStatus(409);
        $this->assertSame($driver->id, $assignment->fresh()->driver_id);
    }

    public function test_repeated_covenant_edits_keep_one_ledger_row_and_a_correct_balance(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-COV');
        [$policy] = $this->policyWithCar($order, '100');
        $this->assertEquals('400.00', $this->branch->fresh()->balance);

        foreach (['150', '120.50', '200'] as $amount) {
            $this->putJson('/api/policies/'.$policy->id, ['covenant_amount' => $amount])->assertOk();
        }

        $rows = TreasuryDeduction::where('covenant_policy_id', $policy->id)->get();
        $this->assertCount(1, $rows);
        $this->assertEquals('200.00', $rows->first()->amount);
        $this->assertEquals('300.00', $this->branch->fresh()->balance);

        // Not enough money: refused and nothing changes.
        $this->putJson('/api/policies/'.$policy->id, ['covenant_amount' => '10000'])->assertStatus(400);
        $this->assertEquals('300.00', $this->branch->fresh()->balance);
        $this->assertEquals(200, $policy->fresh()->covenant_amount);
    }

    public function test_settled_policy_money_and_cars_are_locked(): void
    {
        $this->actingAs($this->admin);
        [$policy] = $this->policyWithCar($this->order('ORD-SET'));
        DB::table('policies')->where('id', $policy->id)->update(['settled' => true]);

        $this->putJson('/api/policies/'.$policy->id, ['covenant_amount' => 999])->assertStatus(409);
        $this->assertEquals('400.00', $this->branch->fresh()->balance);
        // Non-money fields can still be corrected.
        $this->putJson('/api/policies/'.$policy->id, ['covenant_amount' => 100, 'policy_type' => false])->assertOk();
    }

    public function test_users_cannot_edit_policies_of_other_treasuries(): void
    {
        $this->actingAs($this->admin);
        [$policy] = $this->policyWithCar($this->order('ORD-IDOR'));

        $this->actingAs($this->user('idor', 'مدير تشغيل', [$this->main]))
            ->putJson('/api/policies/'.$policy->id, ['covenant_amount' => 1])->assertForbidden();
        $this->assertEquals(100, $policy->fresh()->covenant_amount);
    }

    public function test_covenant_backfill_links_existing_rows_by_reason(): void
    {
        $this->actingAs($this->admin);
        [$policy] = $this->policyWithCar($this->order('ORD-BACKFILL'));
        // Simulate rows written before the link existed (original and edited reasons).
        $row = TreasuryDeduction::where('covenant_policy_id', $policy->id)->firstOrFail();
        $row->update(['covenant_policy_id' => null, 'reason' => 'تعديل مصاريف العهدة لوثيقة رقم #'.$policy->policy_number]);
        $unrelated = TreasuryDeduction::create(['treasury_id' => $this->branch->id, 'user_id' => $this->admin->id,
            'amount' => '5.00', 'type' => 'transport_receipt', 'reason' => 'تصفية وثيقة رقم #'.$policy->policy_number]);

        $migration = require base_path('database/migrations/2026_11_30_000003_link_covenant_deductions_to_policies.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame($policy->id, $row->fresh()->covenant_policy_id);
        $this->assertNull($unrelated->fresh()->covenant_policy_id);
    }

    // ------------------------------------------------------------ safe deletes

    public function test_master_data_in_use_cannot_be_deleted(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-USED');
        [$policy, $vehicle, $driver] = $this->policyWithCar($order);
        $link = $order->shipLineClients()->first();

        $this->deleteJson('/api/vehicles/'.$vehicle->id)->assertStatus(409)->assertJsonPath('used_in.0', 'البوالص');
        $this->deleteJson('/api/drivers/'.$driver->id)->assertStatus(409);
        $this->deleteJson('/api/clients/'.$link->client_id)->assertStatus(409);
        $this->deleteJson('/api/destinations/'.$link->destination_id)->assertStatus(409);
        $this->deleteJson('/api/shipping-lines/'.$link->shipping_line_id)->assertStatus(409);
        $this->assertSame(1, $policy->vehicleDriverAssignments()->count());

        // Unused records still delete normally.
        $this->deleteJson('/api/vehicles/'.Vehicle::create(['vehicle_number' => 'FREE-1'])->id)->assertOk();
        $this->deleteJson('/api/clients/'.Client::create(['client_name' => 'Free'])->id)->assertOk();
    }

    public function test_deleted_users_release_their_login_details(): void
    {
        $user = $this->user('leaver', 'محاسب');
        $token = $user->createToken('t')->plainTextToken;

        $this->actingAs($this->admin)->deleteJson('/api/auth/users/'.$user->id)->assertOk();
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame('leaver#deleted-'.$user->id, User::withTrashed()->find($user->id)->user_name);

        $this->postJson('/api/auth/users', [
            'full_name' => 'New Leaver', 'user_name' => 'leaver', 'email' => 'leaver@example.test',
            'phone_number' => $user->phone_number, 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'محاسب',
        ])->assertSuccessful();
        unset($token);
    }

    // ----------------------------------------------------------- access rules

    public function test_records_of_other_treasuries_cannot_be_read_or_changed_by_id(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-PRIVATE');
        [$policy] = $this->policyWithCar($order);
        $operating = OperatingOrder::where('ship_order_data_id', $order->id)->firstOrFail();
        $assignment = $policy->vehicleDriverAssignments()->firstOrFail();

        $outsider = $this->user('peeker', 'مدير تشغيل', [$this->main]);
        $this->actingAs($outsider);
        $this->getJson('/api/ship-order-data/'.$order->id)->assertForbidden();
        $this->getJson('/api/operating-orders/'.$operating->id)->assertForbidden();
        $this->getJson('/api/policies/'.$policy->id)->assertForbidden();
        $this->deleteJson('/api/vehicle-assignments/'.$assignment->id)->assertForbidden();
        $this->postJson('/api/reports/vehicle-statements/clearance', ['clear_ids' => [$policy->id], 'treasury_id' => $this->main->id])
            ->assertForbidden();

        // Same user, same treasury: allowed.
        $insider = $this->user('insider', 'مدير تشغيل', [$this->branch]);
        $this->actingAs($insider)->getJson('/api/policies/'.$policy->id)->assertOk();
        $this->getJson('/api/ship-order-data/'.$order->id)->assertOk();
    }

    public function test_edit_requests_check_access_before_fields(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-FORM', $this->main);
        $operating = OperatingOrder::firstOrCreate(['ship_order_data_id' => $order->id]);

        // Someone outside the order's treasury gets 403 even with an empty body, never field errors.
        $outsider = $this->user('form-outsider', 'مدير تشغيل', [$this->branch]);
        $this->actingAs($outsider)->putJson('/api/ship-order-data/'.$order->id, [])->assertForbidden();
        $this->putJson('/api/operating-orders/'.$operating->id, ['is_operating_order' => 'x'])->assertForbidden();

        // A user who may edit it gets the usual 422 with field errors.
        $this->actingAs($this->admin)->putJson('/api/ship-order-data/'.$order->id, [])
            ->assertUnprocessable()->assertJsonValidationErrors(['order_type', 'client_id']);
        $this->putJson('/api/operating-orders/'.$operating->id, ['is_operating_order' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_operating_order');

        // Unknown ids are a 404.
        $this->putJson('/api/ship-order-data/999999', [])->assertNotFound();
        $this->putJson('/api/operating-orders/999999', [])->assertNotFound();
    }

    public function test_settlement_must_be_paid_from_a_treasury_the_user_belongs_to(): void
    {
        $this->actingAs($this->admin);
        [$policy] = $this->policyWithCar($this->order('ORD-PAY'));

        $accountant = $this->user('payer', 'محاسب', [$this->branch]);
        $this->actingAs($accountant)
            ->postJson('/api/reports/vehicle-statements/clearance', ['clear_ids' => [$policy->id], 'treasury_id' => $this->main->id])
            ->assertForbidden();
        $this->assertFalse((bool) $policy->fresh()->settled);
        $this->assertEquals('1000.00', $this->main->fresh()->balance);
    }

    public function test_driver_additions_and_cars_are_protected(): void
    {
        $this->actingAs($this->admin);
        $order = $this->order('ORD-EXTRAS');
        [$policy] = $this->policyWithCar($order);
        $assignment = $policy->vehicleDriverAssignments()->firstOrFail();
        $this->postJson('/api/driver-extras', ['vehicle_driver_assignment_id' => $assignment->id,
            'extras' => [['extra_amount' => 25, 'extra_type' => 'مبيت']]])->assertCreated();

        // Removing the car would delete the additions.
        $this->deleteJson('/api/vehicle-assignments/'.$assignment->id)->assertStatus(409);
        $this->assertNotNull($assignment->fresh());

        // After settlement, additions are frozen.
        DB::table('policies')->where('id', $policy->id)->update(['settled' => true]);
        $extra = DriverExtra::where('vehicle_driver_assignment_id', $assignment->id)->firstOrFail();
        $this->putJson('/api/driver-extras/'.$extra->id, ['extra_amount' => 999])->assertStatus(409);
        $this->deleteJson('/api/driver-extras/'.$extra->id)->assertStatus(409);
        $this->assertEquals(25, $extra->fresh()->extra_amount);

        // An order whose money was charged to a treasury cannot move to another one.
        $link = $order->shipLineClients()->first();
        $factory = \App\Models\Factory::create(['factory_name' => 'F', 'client_id' => $link->client_id]);
        $this->putJson('/api/ship-order-data/'.$order->id, ['order_number' => $order->order_number, 'order_type' => 'import',
            'client_id' => $link->client_id, 'shipping_line_id' => $link->shipping_line_id, 'destination_id' => $link->destination_id,
            'factories' => [['factory_id' => $factory->id]], 'bookings' => [['booking_number' => 'BK-MOVE']],
            'contact_loading_name' => 'a', 'contact_loading_number' => '1', 'contact_customs_officer_name' => 'b',
            'contact_customs_officer_number' => '2', 'treasury_id' => $this->main->id])
            ->assertStatus(409);
        $this->assertSame([$this->branch->id], $order->treasuries()->pluck('treasuries.id')->all());
    }

    public function test_treasury_reconcile_matches_ledger_for_api_created_treasuries(): void
    {
        Treasury::query()->delete();
        $this->actingAs($this->admin);
        $mainId = $this->postJson('/api/treasuries', ['name' => 'M', 'is_main' => true, 'balance' => '300.00'])->assertCreated()->json('id');
        $branchId = $this->postJson('/api/treasuries', ['name' => 'B', 'is_main' => false])->assertCreated()->json('id');
        $this->postJson('/api/treasury/deposit', ['amount' => '50.25'])->assertCreated();
        $this->postJson('/api/treasury/send', ['amount' => '100', 'receivable_id' => $branchId])->assertCreated();
        $this->postJson('/api/treasury/deduction', ['treasury_id' => $branchId, 'amount' => '10.10', 'type' => 'اخري'])->assertCreated();
        $this->assertEquals('250.25', Treasury::find($mainId)->balance);

        $this->artisan('treasury:reconcile')->expectsOutputToContain('All treasuries match their ledger.')->assertSuccessful();

        Treasury::whereKey($branchId)->update(['balance' => '1.00']);
        $this->artisan('treasury:reconcile')->expectsOutputToContain('1 treasury balance(s) differ')->assertSuccessful();
    }

    public function test_dashboard_counts_and_scopes_recent_orders(): void
    {
        $this->order('ORD-DASH-1');
        $this->order('ORD-DASH-2', $this->main);
        $this->actingAs($this->admin)->getJson('/api/reports/dashboard')->assertOk()
            ->assertJsonPath('shipOrders', 2)->assertJsonPath('todayShipOrdersCount', 2);

        $this->actingAs($this->user('dash', 'مدير تشغيل', [$this->branch]))->getJson('/api/reports/dashboard')->assertOk()
            ->assertJsonPath('shipOrders', 1)->assertJsonPath('todayShipOrders.0.order_number', 'ORD-DASH-1');
    }
}
