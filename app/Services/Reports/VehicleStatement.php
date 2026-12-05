<?php

namespace App\Services\Reports;

use App\Models\ShipOrderData;
use App\Models\User;
use App\Services\SettlementCalculator as Settlement;
use Illuminate\Http\Request;

/**
 * كشف حساب السيارات: bills per order with the settlement net per bill (the amount
 * the clearance will pay or refund) and totals over every matching bill, one page at a time.
 * Filters: is_cleared, from_date/to_date, vehicle_number, vehicle_type (+ office_name), search.
 */
class VehicleStatement
{
    /**
     * @param  User|null  $viewer  whose treasury access limits the orders (the share-link creator for public links)
     * @return array{page: \Illuminate\Contracts\Pagination\LengthAwarePaginator, body: array<string, mixed>}
     */
    public function build(Request $request, ?User $viewer): array
    {
        // Parse each filter independently — none of them should depend on another being present.
        $isCleared = $request->has('is_cleared')
            ? filter_var($request->input('is_cleared'), FILTER_VALIDATE_BOOLEAN)
            : null;

        $fromDate = $request->filled('from_date') ? $request->input('from_date') : null;
        $toDate = $request->filled('to_date') ? $request->input('to_date') : null;
        $vehicleNumber = $request->filled('vehicle_number') ? $request->input('vehicle_number') : null;
        // Car ownership: office-owned (مكتب) or private (خاص). Unknown values are ignored.
        $vehicleType = in_array($request->input('vehicle_type'), ['office', 'private'], true)
            ? $request->input('vehicle_type')
            : null;
        // Office name only applies to office-owned cars.
        $officeName = ($vehicleType === 'office' && $request->filled('office_name'))
            ? trim((string) $request->input('office_name'))
            : null;

        // When filtering by car type/office, only the matching cars (assignments) of a
        // policy are loaded, so the statement rows and driver-extra totals match the filter.
        $vehicleConstraint = function ($q) use ($vehicleType, $officeName) {
            $q->where('type', $vehicleType);
            if ($officeName !== null) {
                $q->where('office_name', $officeName);
            }
        };
        $assignmentsConstraint = $vehicleType
            ? fn ($q) => $q->whereHas('vehicle', $vehicleConstraint)
            : fn ($q) => $q;
        $search = $request->filled('search') ? trim($request->query('search')) : null;

        // Pick which date column to range on: if the caller told us cleared/not-cleared,
        // use the column that makes sense for that state. Otherwise default to created_at.
        $dateColumn = $isCleared === true ? 'clearance_date' : 'created_at';

        $applyFilters = function ($query) use ($isCleared, $fromDate, $toDate, $vehicleNumber, $vehicleType, $vehicleConstraint, $dateColumn) {
            if (! is_null($isCleared)) {
                if ($isCleared === true) {
                    $query->whereNotNull('clearance_date');
                } else {
                    $query->whereNull('clearance_date');
                }
            }

            if ($fromDate && $toDate) {
                $query->whereBetween($dateColumn, [$fromDate, $toDate]);
            }

            if ($vehicleNumber) {
                $query->whereHas('vehicleDriverAssignments.vehicle', function ($q) use ($vehicleNumber) {
                    $q->where('vehicle_number', 'like', "%{$vehicleNumber}%");
                });
            }

            if ($vehicleType) {
                $query->whereHas('vehicleDriverAssignments.vehicle', $vehicleConstraint);
            }
        };

        $query = ShipOrderData::with([
            'policies' => function ($query) use ($applyFilters, $assignmentsConstraint) {
                $applyFilters($query);
                // All cars on the policy, including those hidden by a car type/office filter.
                $query->withCount('vehicleDriverAssignments as all_vehicles_count');

                $query->with([
                    'vehicleDriverAssignments' => $assignmentsConstraint,
                    'user',
                    'settled_user', // old key, until every frontend reads "settler"
                    'settler',
                    // Deleted (cancelled) receipts must not appear in the statement.
                    'transportReceipts' => fn ($q) => $q->whereNull('cancelled_at')->whereNull('migrated_to_order_receipt_at'),
                    'vehicleDriverAssignments',
                    'vehicleDriverAssignments.vehicle',
                    'vehicleDriverAssignments.driver',
                    'vehicleDriverAssignments.driverExtras',
                ]);
            },
            'shipLineClients.client',
            'shipLineClients.shippingLine',
            'shipLineClients.destination',
            'shipLineClients.shipLineClientFactories.factory',
        ]);

        // Admins (and holders of "view_any reports") see every order; others only their treasuries' orders.
        $query->visibleTo($viewer, 'view_any reports');

        // A vehicle statement is policy-based. Always require at least one policy
        // matching the active filters so unassigned ship orders do not affect the
        // unfiltered report while disappearing from both clearance states.
        $query->whereHas('policies', $applyFilters);

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('ship_order_data.id', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhereHas('shipLineClients.client', function ($q) use ($search) {
                        $q->where('client_name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('policies', function ($q) use ($search) {
                        $q->where('policy_number', 'like', "%{$search}%")
                            ->orWhereHas('vehicleDriverAssignments.driver', function ($q) use ($search) {
                                $q->where('driver_name', 'like', "%{$search}%");
                            })
                            ->orWhereHas('vehicleDriverAssignments.vehicle', function ($q) use ($search) {
                                $q->where('vehicle_number', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $totalNoloanSum = 0;
        $totalCovenantAmountSum = 0;
        $totalDriverExtrasSum = 0;

        // Preserve report totals across all matching orders while loading them in bounded batches.
        $totalsQuery = clone $query;
        $totalsQuery->setEagerLoads([
            'policies' => function ($query) use ($applyFilters, $assignmentsConstraint) {
                $applyFilters($query);
                $query->with([
                    'vehicleDriverAssignments' => $assignmentsConstraint,
                    'vehicleDriverAssignments.driverExtras',
                ]);
            },
        ]);
        $totalsQuery->chunkById(100, function ($shipOrders) use (&$totalNoloanSum, &$totalCovenantAmountSum, &$totalDriverExtrasSum) {
            foreach ($shipOrders as $shipOrder) {
                foreach ($shipOrder->policies as $policy) {
                    // Settlement applies the ship-order noloan amount to each policy,
                    // so aggregate it at the same level as covenant and driver extras.
                    // This also makes cleared + uncleared totals reconcile with "all"
                    // when an order contains policies in both states.
                    $totalNoloanSum += Settlement::cents($shipOrder->noloans);
                    $totalCovenantAmountSum += Settlement::cents($policy->covenant_amount);
                    $totalDriverExtrasSum += Settlement::extrasCents($policy);
                }
            }
        }, 'ship_order_data.id', 'id');

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $page = $query->orderBy('ship_order_data.id')->paginate($perPage);

        $vehiclesWithExtras = $page->getCollection()->map(function ($shipOrder) use ($vehicleType) {
            $driverExtrasSum = 0;
            $covenantAmountSum = 0;
            $noloans = $shipOrder->noloans ?? 0;

            foreach ($shipOrder->policies as $policy) {
                $covenantAmountSum += Settlement::cents($policy->covenant_amount);
                $driverExtrasSum += Settlement::extrasCents($policy);
                $assignments = Settlement::assignments($policy);

                // Same formula the settlement pays (with the loaded, possibly filtered, cars).
                $policy->net_amount = Settlement::toNumber(Settlement::policyNetCents($policy, $noloans));
                // > 0 when a car type/office filter hides some of this policy's cars. Settlement
                // loads the policy's car without the filter, so such policies must be settled
                // without it. Unfiltered statements keep their existing behaviour (0).
                $policy->other_vehicles_count = $vehicleType
                    ? max(0, (int) ($policy->all_vehicles_count ?? 0) - $assignments->count())
                    : 0;
            }

            $shipOrder->driver_extras_total = Settlement::toNumber($driverExtrasSum);
            $shipOrder->covenant_amount_total = Settlement::toNumber($covenantAmountSum);
            $shipOrder->noloans = $noloans;

            return $shipOrder;
        });

        $netAmount = Settlement::netCents($totalNoloanSum, $totalCovenantAmountSum, $totalDriverExtrasSum);

        return [
            'page' => $page,
            'body' => [
                'success' => true,
                'data' => $vehiclesWithExtras,
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'from' => $page->firstItem(),
                    'to' => $page->lastItem(),
                ],
                'totals' => [
                    'total_noloan' => Settlement::toNumber($totalNoloanSum),
                    'total_covenant_amount' => Settlement::toNumber($totalCovenantAmountSum),
                    'total_driver_extras' => Settlement::toNumber($totalDriverExtrasSum),
                    'net_amount' => Settlement::toNumber($netAmount),
                ],
            ],
        ];
    }
}
