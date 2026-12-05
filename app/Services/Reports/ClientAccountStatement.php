<?php

namespace App\Services\Reports;

use App\Models\ShipOrderData;
use App\Models\User;
use App\Services\SettlementCalculator as Settlement;
use Illuminate\Http\Request;

/**
 * كشف حساب العميل: the client's orders with bills, receipts, driver additions and totals.
 * Money totals are added in cents (SettlementCalculator); noloans counts once per order here.
 */
class ClientAccountStatement
{
    /** Transport receipt amounts, in the order the statement page lists them. */
    public const RECEIPT_FIELDS = [
        'army_scales',
        'roads_and_bridges',
        'road_cards',
        'governorate_voucher',
        'tips',
        'official_receipts',
        'overnight_leave',
        'tarif_receipts',
        'third_party_car_rental',
        'customs_clearance',
        'bill_of_lading_amendment',
        'third_party_vehicle_leave',
        'brokers',
        'vgm',
        'x_ray',
        'data_entry',
        'yard_receipts',
        'port_authority_receipts',
        'port_weight_fees',
        'agency_receipts',
        'explosives_receipt',
        'bascule_scale_receipt',
        'cashier_receipt',
        'reweighing_receipt',
        'sina_marine_receipts',
        'tunnel_ferry_receipts',
        'container_repair_receipt',
        'x_ray_leave',
        'allocation',
        'guarantee',
        'form',
        'port_receipts',
    ];

    /**
     * @param  User|null  $viewer  whose treasury access limits the orders (the share-link creator for public links)
     * @return array<string, mixed>|null null when no order matches
     */
    public function build(Request $request, ?User $viewer): ?array
    {
        // Search ship orders by order number and/or client name
        $query = ShipOrderData::with([
            'shipPolicies',
            'shipBookings',
            'shipLineClients.client',
            'shipLineClients.shipLineClientFactories.factory',
            'operatingOrder',
            'policies.vehicleDriverAssignments.vehicle',
            'policies.vehicleDriverAssignments.driver',
            'policies.vehicleDriverAssignments.driverExtras',
            'policies.transportReceipts' => fn ($q) => $q->whereNull('cancelled_at')->whereNull('migrated_to_order_receipt_at'),
            'policies',
            'transportReceipt' => fn ($q) => $q->whereNull('cancelled_at')->whereNull('migrated_to_order_receipt_at'),
            'orderReceipts.items',
            'orderReceipts.client',
        ]);

        // Admins (and holders of "view_any reports") see every order; others only their treasuries' orders.
        $query->visibleTo($viewer, 'view_any reports');
        $number = $request->number;
        // The client report page sends "name"; older callers send "clientName".
        $clientName = $request->clientName ?? $request->name;

        // Apply filters if parameters are provided
        if (! empty($number)) {
            $query->where('order_number', 'LIKE', "%{$number}%");
        }

        if (! empty($clientName)) {
            $query->whereHas('shipLineClients.client', function ($query) use ($clientName) {
                $query->where('client_name', 'LIKE', "%{$clientName}%");
            });
        }

        if ($request->filled('client_id')) {
            $query->whereHas('shipLineClients', fn ($q) => $q->where('client_id', $request->client_id));
        }
        $shipOrders = $query->get();

        if ($shipOrders->isEmpty()) {
            return null;
        }

        // Initialize totals
        $totalShipOrdersCount = $shipOrders->count();
        $totalOperatingOrders = 0;
        $totalOrdersNoloans = 0;
        $totalTransportReceiptsSum = 0;
        $totalOrderReceiptsSum = 0;
        $totalNoloanSum = 0;
        $totalDriverExtrasSum = 0;
        $totalCovenantAmountSum = 0;

        $shipOrdersDetails = [];

        foreach ($shipOrders as $shipOrder) {
            $orderReceipts = $shipOrder->orderReceipts->filter(function ($receipt) use ($clientName, $request) {
                if ($request->filled('client_id') && $receipt->client_id != $request->client_id) {
                    return false;
                }

                return empty($clientName) || mb_stripos($receipt->client->client_name ?? '', $clientName) !== false;
            })->values();
            $orderReceiptsSum = $orderReceipts->where('status', 'posted')->sum(fn ($r) => \App\Services\ReceiptAccounting::cents($r->total));
            $totalOrderReceiptsSum += $orderReceiptsSum;
            // Count operating orders
            $operatingOrdersCount = $shipOrder->operatingOrder ? 1 : 0;
            $totalOperatingOrders += $operatingOrdersCount;

            // Add noloans
            $noloans = $shipOrder->noloans ?? 0;
            $noloansCents = Settlement::cents($noloans);
            $totalOrdersNoloans += $noloansCents;

            // Calculate transport receipts sum for this ship order
            $transportReceiptsSum = 0;
            foreach ($shipOrder->transportReceipt ?? [] as $receipt) {
                foreach (self::RECEIPT_FIELDS as $field) {
                    $transportReceiptsSum += Settlement::cents($receipt->{$field});
                }
            }
            $totalTransportReceiptsSum += $transportReceiptsSum;

            // =========================
            // FIX: vehicleDriverAssignments is a hasMany relation (a Collection),
            // not a single model. Must loop over each assignment.
            // GUARD: some rows can resolve this to a non-Collection (e.g. bool)
            // if there's an attribute/relation name collision on the Policy
            // model — coerce to an empty collection instead of crashing.
            // =========================
            $driverExtrasSum = 0;
            $covenantAmountSum = 0;
            foreach ($shipOrder->policies as $policy) {
                $driverExtrasSum += Settlement::extrasCents($policy);
                $covenantAmountSum += Settlement::cents($policy->covenant_amount);
            }
            $totalDriverExtrasSum += $driverExtrasSum;
            $totalCovenantAmountSum += $covenantAmountSum;

            // Add to total noloan sum (once per order in this statement)
            $totalNoloanSum += $noloansCents;

            // Prepare ship order details
            $shipOrdersDetails[] = [
                'order_number' => $shipOrder->order_number,
                'order_id' => $shipOrder->id,
                'order_type' => $shipOrder->order_type,
                'orderBooking' => $shipOrder->shipBookings->map(function ($booking) {
                    return [
                        'booking_number' => $booking->booking_number,
                        'booking_date' => $booking->booking_date,
                    ];
                }),
                'orderPolicy' => $shipOrder->shipPolicies->map(function ($policy) {
                    return [
                        'policy_number' => $policy->policy_number,
                        'policy_date' => $policy->policy_date,
                    ];
                }),
                'noloans' => $noloans,
                'shipping_date' => $shipOrder->shipping_date,
                'aging_date' => $shipOrder->aging_date,
                'containers_type' => $shipOrder->containers_type,
                'containers_number' => $shipOrder->containers_number,
                'loading_way' => $shipOrder->loading_way,
                'transfers_count' => $shipOrder->transfers_count,
                'has_operating_order' => $operatingOrdersCount > 0,
                'transport_receipts_sum' => Settlement::toNumber($transportReceiptsSum),
                'order_receipts' => $orderReceipts,
                'order_receipts_sum' => \App\Services\ReceiptAccounting::decimal($orderReceiptsSum),
                'driver_extras_total' => Settlement::toNumber($driverExtrasSum),
                'covenant_amount_total' => Settlement::toNumber($covenantAmountSum),
                'transportReceipt' => ($shipOrder->transportReceipt ?? collect())->map(function ($transportReceipt) {
                    $policy = $transportReceipt->policy;

                    return [
                        'policy_number' => $policy->policy_number ?? null,
                        'covenant_amount' => $policy->covenant_amount ?? null,
                        'clearance_date' => $policy->clearance_date ?? null,
                        'transport_receipt_details' => $transportReceipt->only(self::RECEIPT_FIELDS),
                    ];
                }),
                // =========================
                // FIX: flatMap over each policy's assignments (plural relation)
                // instead of treating the relation as a single record.
                // GUARD: same non-Collection coercion as above.
                // =========================
                'vehicle_driver_assignments' => $shipOrder->policies->flatMap(function ($policy) {
                    return Settlement::assignments($policy)->map(function ($assignment) {
                        return [
                            'id' => $assignment->id,
                            'vehicle_info' => $assignment->vehicle ?? null,
                            'driver_info' => $assignment->driver ?? null,
                            'driver_extras' => $assignment->driverExtras ?? null,
                        ];
                    });
                })->unique('id')->values(),
                'clients' => $shipOrder->shipLineClients->map(function ($shipLineClient) {
                    return [
                        'client_name' => $shipLineClient->client->client_name ?? null,
                        'contact_number' => $shipLineClient->client->contact_number ?? null,
                        'factory_name' => $shipLineClient->shipLineClientFactories->map(function ($f) {
                            return $f->factory->factory_name ?? null;
                        })->filter()->implode(', ') ?: null,
                    ];
                }),
            ];
        }

        // Calculate net amount
        $netAmount = Settlement::netCents($totalNoloanSum, $totalCovenantAmountSum, $totalDriverExtrasSum) + $totalOrderReceiptsSum;

        return [
            'ship_orders_count' => $totalShipOrdersCount,
            'operating_orders' => $totalOperatingOrders,
            'total_orders_noloans' => Settlement::toNumber($totalOrdersNoloans),
            'ship_orders_details' => $shipOrdersDetails,
            'total_sum_transport_receipts' => Settlement::toNumber($totalTransportReceiptsSum),
            'total_sum_order_receipts' => \App\Services\ReceiptAccounting::decimal($totalOrderReceiptsSum),
            'total_sum_noloan' => Settlement::toNumber($totalNoloanSum),
            'total_driver_extras' => Settlement::toNumber($totalDriverExtrasSum),
            'total_covenant_amount' => Settlement::toNumber($totalCovenantAmountSum),
            'net_amount' => Settlement::toNumber($netAmount),
            'policies' => $shipOrders->pluck('policies')->flatten()->unique('id')->values(),
        ];
    }
}
