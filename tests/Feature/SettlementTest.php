<?php

namespace Tests\Feature;

use App\Models\DriverExtra;
use App\Models\Drivers;
use App\Models\Policy;
use App\Models\ShipOrderData;
use App\Models\Treasury;
use App\Models\TreasuryDeduction;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Settlement net per bill = order noloans − bill covenant + driver additions.
 * These tests pin the amounts the settlement and the statements produce, so the
 * shared calculator cannot change them.
 */
class SettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Treasury $treasury;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->admin = User::where('email', 'admin@alraya.com')->firstOrFail();
        $this->actingAs($this->admin);
        $this->treasury = Treasury::create(['name' => 'Branch', 'balance' => '1000.00']);
    }

    private function order(string $noloans): ShipOrderData
    {
        $this->seq++;
        $order = ShipOrderData::create(['order_number' => "ORD-SET-{$this->seq}", 'order_type' => 'import', 'noloans' => $noloans, 'transfers_count' => 5]);
        $order->treasuries()->attach($this->treasury);

        return $order;
    }

    /** A bill with one car and the given driver additions. */
    private function bill(ShipOrderData $order, string $covenant, array $extras = []): Policy
    {
        $this->seq++;
        $operatingId = DB::table('operating_orders')->where('ship_order_data_id', $order->id)->value('id')
            ?? DB::table('operating_orders')->insertGetId(['ship_order_data_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        $policy = Policy::create(['ship_order_data_id' => $order->id, 'operating_order_id' => $operatingId, 'policy_type' => false,
            'policy_number' => "P-{$this->seq}"]);
        // Set directly: creating with a covenant would post it to the treasury through the API flow only.
        DB::table('policies')->where('id', $policy->id)->update(['covenant_amount' => $covenant]);
        $assignment = VehicleDriverAssignment::create(['policy_id' => $policy->id,
            'vehicle_id' => Vehicle::create(['vehicle_number' => "CAR-{$this->seq}"])->id,
            'driver_id' => Drivers::create(['driver_name' => "D{$this->seq}", 'phone_number' => "p{$this->seq}",
                'identification_number' => "i{$this->seq}", 'license_number' => "l{$this->seq}"])->id]);
        foreach ($extras as $amount) {
            DriverExtra::create(['vehicle_driver_assignment_id' => $assignment->id, 'extra_amount' => $amount, 'extra_type' => 'مبيت']);
        }

        return $policy->fresh();
    }

    private function settle(array $policies)
    {
        return $this->postJson('/api/reports/vehicle-statements/clearance', [
            'clear_ids' => array_map(fn ($p) => $p->id, $policies), 'treasury_id' => $this->treasury->id,
        ]);
    }

    public function test_positive_net_is_paid_from_the_treasury(): void
    {
        $policy = $this->bill($this->order('1000.50'), '200.25', ['49.90', '50.10']);

        $this->settle([$policy])->assertOk();

        // 1000.50 − 200.25 + 100.00 = 900.25
        $this->assertEquals('99.75', $this->treasury->fresh()->balance);
        $row = TreasuryDeduction::where('treasury_id', $this->treasury->id)->sole();
        $this->assertEquals(900.25, (float) $row->amount);
        $this->assertSame('transport_receipt', $row->type);
        $this->assertSame('تصفية وثيقة رقم #'.$policy->policy_number, $row->reason);
        $this->assertTrue((bool) $policy->fresh()->settled);
    }

    public function test_negative_net_returns_the_rest_of_the_covenant(): void
    {
        $policy = $this->bill($this->order('100.00'), '300.10');

        $this->settle([$policy])->assertOk();

        // 100.00 − 300.10 = −200.10 → returned to the treasury
        $this->assertEquals('1200.10', $this->treasury->fresh()->balance);
        $row = TreasuryDeduction::where('treasury_id', $this->treasury->id)->sole();
        $this->assertEquals(200.10, (float) $row->amount);
        $this->assertSame('refund', $row->type);
        $this->assertSame('استرداد متبقي عهدة بعد تصفية وثيقة رقم #'.$policy->policy_number, $row->reason);
    }

    public function test_zero_net_writes_no_ledger_row(): void
    {
        $policy = $this->bill($this->order('300.00'), '350.00', ['50.00']);

        $this->settle([$policy])->assertOk();

        $this->assertEquals('1000.00', $this->treasury->fresh()->balance);
        $this->assertSame(0, TreasuryDeduction::count());
        $this->assertTrue((bool) $policy->fresh()->settled);
    }

    public function test_a_batch_is_checked_against_the_running_balance_and_is_all_or_nothing(): void
    {
        $order = $this->order('600.00');
        $first = $this->bill($order, '0');
        $second = $this->bill($order, '0');

        // 600 + 600 > 1000: the second bill cannot be paid, so nothing is settled.
        $this->settle([$first, $second])->assertStatus(400)
            ->assertJsonPath('message', 'الرصيد غير كافٍ في الخزينة (Branch) لتسوية الوثيقة رقم #'.$second->policy_number);
        $this->assertEquals('1000.00', $this->treasury->fresh()->balance);
        $this->assertSame(0, TreasuryDeduction::count());
        $this->assertFalse((bool) $first->fresh()->settled);

        // One positive and one refund in the same batch.
        $refund = $this->bill($this->order('10.00'), '110.55');
        $this->settle([$first, $refund])->assertOk();
        $this->assertEquals('500.55', $this->treasury->fresh()->balance); // 1000 − 600 + 100.55
        $this->assertSame(2, TreasuryDeduction::count());
    }

    public function test_vehicle_statement_net_per_bill_and_totals(): void
    {
        $order = $this->order('1000.50');
        $a = $this->bill($order, '200.25', ['49.90', '50.10']);
        $b = $this->bill($order, '0.10', ['0.20']);

        $response = $this->getJson('/api/reports/vehicle-statements')->assertOk();

        $totals = $response->json('totals');
        // noloans counted once per bill: 2 × 1000.50
        $this->assertEqualsWithDelta(2001.00, $totals['total_noloan'], 0.0001);
        $this->assertEqualsWithDelta(200.35, $totals['total_covenant_amount'], 0.0001);
        $this->assertEqualsWithDelta(100.20, $totals['total_driver_extras'], 0.0001);
        $this->assertEqualsWithDelta(1900.85, $totals['net_amount'], 0.0001);

        $row = $response->json('data.0');
        $this->assertEqualsWithDelta(100.20, $row['driver_extras_total'], 0.0001);
        $this->assertEqualsWithDelta(200.35, $row['covenant_amount_total'], 0.0001);
        $nets = collect($row['policies'])->pluck('net_amount', 'id');
        $this->assertEqualsWithDelta(900.25, $nets[$a->id], 0.0001);
        $this->assertEqualsWithDelta(1000.60, $nets[$b->id], 0.0001);
    }

    public function test_vehicle_statement_names_who_settled_the_bill(): void
    {
        $policy = $this->bill($this->order('10.00'), '0');
        $this->settle([$policy])->assertOk();

        $row = collect($this->getJson('/api/reports/vehicle-statements')->assertOk()->json('data.0.policies'))->firstWhere('id', $policy->id);
        $this->assertSame($this->admin->id, $row['settler']['id']);
        $this->assertSame($this->admin->id, $row['settled_user']['id'], 'old key kept for the deployed frontend');
        // "settled_by" stays unset: the page shows the bill creator under that key.
        $this->assertArrayNotHasKey('settled_by', $row);
    }

    public function test_client_statement_totals(): void
    {
        $order = $this->order('1000.50');
        $first = $this->bill($order, '200.25', ['49.90', '50.10']);
        $this->bill($order, '0.10', ['0.20']);
        \App\Models\TransportReceipt::create(['ship_order_id' => $order->id, 'policy_id' => $first->id,
            'treasury_id' => $this->treasury->id, 'port_receipts' => '10.10', 'tips' => '0.20', 'form' => '5']);

        $data = $this->getJson('/api/reports/client-account-statements')->assertOk()->json('data');

        $this->assertEqualsWithDelta(15.30, $data['total_sum_transport_receipts'], 0.0001);
        $this->assertEqualsWithDelta(15.30, $data['ship_orders_details'][0]['transport_receipts_sum'], 0.0001);
        $details = $data['ship_orders_details'][0]['transportReceipt'][0];
        $this->assertSame($first->policy_number, $details['policy_number']);
        // Field order is what the statement page lists.
        $this->assertSame(['army_scales', 'roads_and_bridges'], array_slice(array_keys($details['transport_receipt_details']), 0, 2));
        $this->assertSame('port_receipts', array_key_last($details['transport_receipt_details']));
        $this->assertCount(32, $details['transport_receipt_details']);

        // Here noloans is counted once per order.
        $this->assertEqualsWithDelta(1000.50, $data['total_sum_noloan'], 0.0001);
        $this->assertEqualsWithDelta(1000.50, $data['total_orders_noloans'], 0.0001);
        $this->assertEqualsWithDelta(200.35, $data['total_covenant_amount'], 0.0001);
        $this->assertEqualsWithDelta(100.20, $data['total_driver_extras'], 0.0001);
        $this->assertEqualsWithDelta(900.35, $data['net_amount'], 0.0001);
        $this->assertSame('0.00', $data['total_sum_order_receipts']);
        $detail = $data['ship_orders_details'][0];
        $this->assertEqualsWithDelta(100.20, $detail['driver_extras_total'], 0.0001);
        $this->assertEqualsWithDelta(200.35, $detail['covenant_amount_total'], 0.0001);
    }
}
