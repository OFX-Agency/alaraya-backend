<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Destination;
use App\Models\Drivers;
use App\Models\Factory;
use App\Models\OperatingOrder;
use App\Models\Policy;
use App\Models\ShipBooking;
use App\Models\ShipContainersDetail;
use App\Models\ShipOrderData;
use App\Models\ShippingLine;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two people saving an order or a bill at the same moment must both succeed with
 * different numbers instead of one of them getting an error.
 */
class NumberRaceTest extends TestCase
{
    use RefreshDatabase;

    private Treasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->actingAs(User::where('email', 'admin@alraya.com')->firstOrFail());
        $this->treasury = Treasury::create(['name' => 'Main', 'is_main' => true, 'balance' => '1000.00']);
    }

    private function orderPayload(string $number, string $booking): array
    {
        $client = Client::create(['client_name' => 'C '.$booking]);

        return [
            'order_number' => $number, 'order_type' => 'export', 'treasury_id' => $this->treasury->id,
            'client_id' => $client->id,
            'shipping_line_id' => ShippingLine::create(['shipping_line_name' => 'L'])->id,
            'destination_id' => Destination::create(['destination_name' => 'D'])->id,
            'factories' => [['factory_id' => Factory::create(['factory_name' => 'F', 'client_id' => $client->id])->id]],
            'bookings' => [['booking_number' => $booking]],
            'contact_loading_name' => 'a', 'contact_loading_number' => '1',
            'contact_customs_officer_name' => 'b', 'contact_customs_officer_number' => '2',
        ];
    }

    private function rawOrder(string $number): void
    {
        DB::table('ship_order_data')->insert(['order_number' => $number, 'order_type' => 'import', 'noloans' => 0,
            'transfers_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_suggested_order_number_taken_meanwhile_gets_the_next_free_one(): void
    {
        $suggested = trim($this->getJson('/api/ship-order-number')->assertOk()->getContent(), '"');
        $this->assertMatchesRegularExpression(ShipOrderData::AUTO_NUMBER_PATTERN, $suggested);

        // Another user saves with the same suggestion first.
        $this->postJson('/api/ship-order-data', $this->orderPayload($suggested, 'BK-1'))->assertCreated()
            ->assertJsonPath('order_number_changed', false);
        $second = $this->postJson('/api/ship-order-data', $this->orderPayload($suggested, 'BK-2'))->assertCreated()
            ->assertJsonPath('order_number_changed', true)
            ->json('data.order_number');

        $this->assertNotSame($suggested, $second);
        $this->assertSame(2, ShipOrderData::count());
    }

    public function test_an_order_saved_at_the_same_instant_is_retried_with_a_fresh_number(): void
    {
        $suggested = trim($this->getJson('/api/ship-order-number')->getContent(), '"');
        $attempts = 0;
        // Simulates the database rejecting the number because another request saved it
        // between our check and our insert. (Here the duplicate row is undone with the
        // failed insert; in a real race the other request has already committed it.)
        ShipOrderData::creating(function (ShipOrderData $order) use (&$attempts) {
            if (++$attempts === 1) {
                $this->rawOrder($order->order_number);
            }
        });

        $number = $this->postJson('/api/ship-order-data', $this->orderPayload($suggested, 'BK-3'))->assertCreated()
            ->json('data.order_number');

        $this->assertSame(2, $attempts, 'the clash was caught and the save retried');
        $this->assertSame(1, ShipOrderData::where('order_number', $number)->count());
    }

    public function test_a_hand_typed_order_number_must_still_be_unique(): void
    {
        $this->rawOrder('CUSTOM-1');
        $this->postJson('/api/ship-order-data', $this->orderPayload('CUSTOM-1', 'BK-4'))
            ->assertUnprocessable()->assertJsonValidationErrors('order_number');
    }

    public function test_order_counter_continues_past_9999_and_skips_used_numbers(): void
    {
        DB::table('number_sequences')->where('name', 'ship_order')->update(['last_value' => 9999]);
        $today = now()->format('Y-m-d');
        $this->rawOrder("ORD-{$today}-10000"); // e.g. imported data already using the next number

        $this->assertSame("ORD-{$today}-10001", ShipOrderData::nextOrderNumber());
        $this->assertSame("ORD-{$today}-10002", ShipOrderData::nextOrderNumber());
    }

    public function test_counters_start_after_numbers_already_in_use(): void
    {
        $this->rawOrder('ORD-2026-01-01-0041');
        $this->rawOrder('ORD-2025-12345678'); // hand-typed, not the system format: ignored
        $payload = $this->policyPayload();
        DB::table('policies')->insert(['policy_number' => 'BL-00077', 'ship_order_data_id' => $payload['ship_order_data_id'],
            'operating_order_id' => $payload['operating_order_id'], 'policy_type' => false, 'deleted_at' => now()]);
        DB::table('number_sequences')->delete();

        $migration = require base_path('database/migrations/2026_12_02_000001_create_number_sequences_table.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(42, \App\Support\NumberSequence::peek('ship_order'));
        $this->assertSame('BL-00078', \App\Models\Policy::generatePolicyNumber());
    }

    private function policyPayload(): array
    {
        $order = ShipOrderData::create(['order_number' => 'ORD-P-'.uniqid(), 'order_type' => 'import', 'noloans' => 0, 'transfers_count' => 10]);
        $order->treasuries()->attach($this->treasury);
        $booking = ShipBooking::create(['ship_order_data_id' => $order->id, 'booking_number' => 'B-'.uniqid()]);

        return [
            'ship_order_data_id' => $order->id,
            'operating_order_id' => OperatingOrder::create(['ship_order_data_id' => $order->id])->id,
            'covenant_amount' => 0,
            'vehicle_driver_assignments' => [[
                'vehicle_id' => Vehicle::create(['vehicle_number' => 'V-'.uniqid()])->id,
                'driver_id' => Drivers::create(['driver_name' => 'D', 'phone_number' => uniqid(), 'identification_number' => uniqid(), 'license_number' => uniqid()])->id,
                'ship_container_ids' => [ShipContainersDetail::create(['booking_id' => $booking->id, 'container_number' => 'C'])->id],
            ]],
        ];
    }

    public function test_a_bill_saved_at_the_same_instant_is_retried_with_a_fresh_number(): void
    {
        $first = $this->postJson('/api/policies', $this->policyPayload())->assertCreated()->json('policy.policy_number');

        $attempts = 0;
        Policy::creating(function (Policy $policy) use (&$attempts) {
            if (++$attempts === 1) {
                // The database rejects the number this bill just picked (see the order test).
                DB::table('policies')->insert(['policy_number' => $policy->policy_number,
                    'ship_order_data_id' => $policy->ship_order_data_id, 'operating_order_id' => $policy->operating_order_id,
                    'policy_type' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $second = $this->postJson('/api/policies', $this->policyPayload())->assertCreated()->json('policy.policy_number');

        $this->assertSame(2, $attempts, 'the clash was caught and the save retried');
        $this->assertSame('BL-00001', $first);
        $this->assertSame(1, Policy::where('policy_number', $second)->count());
        $this->assertSame(2, Policy::count());
    }

    public function test_bill_numbers_skip_numbers_already_used(): void
    {
        $payload = $this->policyPayload();
        DB::table('policies')->insert([
            ['policy_number' => 'BL-00002', 'ship_order_data_id' => $payload['ship_order_data_id'], 'operating_order_id' => $payload['operating_order_id'], 'policy_type' => false],
            ['policy_number' => 'BL-00001', 'ship_order_data_id' => $payload['ship_order_data_id'], 'operating_order_id' => $payload['operating_order_id'], 'policy_type' => false],
        ]);

        $this->assertSame('BL-00003', $this->postJson('/api/policies', $payload)->assertCreated()->json('policy.policy_number'));
    }
}
