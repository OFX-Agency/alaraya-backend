<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\ShipOrderData;
use App\Models\VehicleDriverAssignment;
use App\Models\TreasuryDeduction;
use App\Models\TransportReceipt;
use App\Services\ReceiptAccounting as Money;
use App\Support\UniqueNumber;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PolicyController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();

        try {
            $query = Policy::query()->with([
                // ship order data and its related data
                'shipOrderData',
                'shipOrderData.shipLineClients',
                'shipOrderData.shipPolicies',
                'shipOrderData.shipPolicies.shipContainersDetails',
                'shipOrderData.shipBookings',
                'shipOrderData.shipBookings.clearanceData',
                'shipOrderData.shipBookings.shipContainersDetails',
                'shipOrderData.shipContactData',
                // operating order and its related data
                'operatingOrder',
                'vehicleDriverAssignments',
                'vehicleDriverAssignments.vehicle',
                'vehicleDriverAssignments.driver',
                'vehicleDriverAssignments.shipContainers',
                'user',
            ]);

            if (!($user->can('view_any policies') || $user->hasRole('admin'))) {
                $query->whereHas('shipOrderData.treasuries', function ($q) use ($user) {
                    $q->whereIn('treasuries.id', $user->treasuries->pluck('id'));
                });
            }

            if ($request->filled('search')) {
                $search = trim($request->query('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('id', 'like', "%{$search}%")
                        ->orWhere('policy_number', 'like', "%{$search}%")
                        ->orWhereHas('shipOrderData', function ($q) use ($search) {
                            $q->where('order_number', 'like', "%{$search}%");
                        })
                        ->orWhereHas('shipOrderData.shipLineClients.client', function ($q) use ($search) {
                            $q->where('client_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('shipOrderData.shipContactData', function ($q) use ($search) {
                            $q->where('contact_loading_name', 'like', "%{$search}%")
                                ->orWhere('contact_customs_officer_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('vehicleDriverAssignments.driver', function ($q) use ($search) {
                            $q->where('driver_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('vehicleDriverAssignments.vehicle', function ($q) use ($search) {
                            $q->where('vehicle_number', 'like', "%{$search}%");
                        });
                });
            }

            $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
            $policies = $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($perPage);

            return response()->json($policies);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to retrieve policies: ' . $this->safeError($e)], 500);
        }
    }

    public function create()
    {
        $shipOrderData = ShipOrderData::with(['policies'])->get();
        return response()->json($shipOrderData);
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'ship_order_data_id' => 'required|exists:ship_order_data,id',
                'operating_order_id' => 'required|exists:operating_orders,id',
                'covenant_amount' => 'nullable|numeric|min:0',
                'policy_type' => 'boolean',
                'policy_aging_date' => 'required_if:policy_type,true|nullable|string',
                'policy_loading_date' => 'required_if:policy_type,true|nullable|string',
                'vehicle_driver_assignments' => 'required|array|min:1|max:1', // one car per bill
                'vehicle_driver_assignments.*.vehicle_id' => 'required|exists:vehicles,id',
                'vehicle_driver_assignments.*.driver_id' => 'required|exists:drivers,id',
                'vehicle_driver_assignments.*.ship_container_ids' => 'nullable|array',
                'vehicle_driver_assignments.*.ship_container_ids.*' => 'nullable|exists:ship_containers_details,id',
            ]);

            $shipOrderData = ShipOrderData::findOrFail($validated['ship_order_data_id']);
            self::authorizeOrder($request->user(), $shipOrderData->id);

            if (!$shipOrderData->canCreateMorePolicies()) {
                return response()->json([
                    'message' => 'Cannot create more policies. Maximum limit of ' . $shipOrderData->transfers_count . ' policies reached.',
                    'remaining_slots' => $shipOrderData->remainingPolicySlots()
                ], 422);
            }

            DB::beginTransaction();
            // Create policy
            $policyData = $request->only([
                'ship_order_data_id',
                'operating_order_id',
                'covenant_amount',
                'policy_type',
                'policy_aging_date',
                'policy_loading_date'
            ]);



            $policyData['user_id'] = auth()->id(); // Assuming you want to associate the policy with the authenticated user
            // The bill number is generated on save; retry with a fresh one if another bill
            // saved at the same moment took it.
            $policy = UniqueNumber::retry('policy_number', fn () => Policy::create($policyData));
            $treasury = $shipOrderData->treasuries()->lockForUpdate()->first();

            if ($treasury) {
                $covenantAmount = $policyData['covenant_amount'] ?? 0;

                if ($covenantAmount > 0) {
                    if ($treasury->balance < $covenantAmount) {
                        DB::rollBack();

                        return response()->json([
                            'message' => 'الرصيد غير كافٍ في الخزينة'
                        ], 400);
                    }

                    $treasury->balance -= $covenantAmount;
                    $treasury->save();

                    $treasury->deductions()->create([
                        'user_id' => $policyData['user_id'],
                        'amount' => $covenantAmount,
                        'reason' => self::covenantReason($policy),
                        'type' => 'transport_receipt',
                        'covenant_policy_id' => $policy->id,
                    ]);
                }
            }

            // Create vehicle driver assignments with multiple containers
            $assignments = [];
            if (isset($validated['vehicle_driver_assignments'])) {
                foreach ($validated['vehicle_driver_assignments'] as $assignmentData) {
                    $assignment = VehicleDriverAssignment::create([
                        'vehicle_id' => $assignmentData['vehicle_id'],
                        'driver_id' => $assignmentData['driver_id'],
                        'policy_id' => $policy->id,
                    ]);

                    if (isset($assignmentData['ship_container_ids'])) {
                        // Attach multiple ship containers to the assignment
                        $assignment->syncShipContainers($assignmentData['ship_container_ids']);
                    }
                    $assignments[] = $assignment->load(['vehicle', 'driver', 'shipContainers']);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Policy created successfully with vehicle assignments and containers',
                'policy' => $policy->load(['shipOrderData', 'operatingOrder', 'vehicleDriverAssignments.vehicle', 'vehicleDriverAssignments.driver', 'vehicleDriverAssignments.shipContainers', 'user'])
            ], 201);
        } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json([
                'message' => 'Failed to create policy',
                'error' => 'تعذر إنشاء البوليصة، لم يتم تنفيذ أي تغيير.',
            ], 500);
        }
    }

    public function show(string $id)
    {
        $policy = Policy::with([
            // ship order data and its related data
            'shipOrderData',
            'shipOrderData.shipLineClients',
            'shipOrderData.shipLineClients.client',
            'shipOrderData.shipLineClients.shippingLine',
            'shipOrderData.shipLineClients.destination',
            'shipOrderData.shipLineClients.shipLineClientFactories.factory',
            'shipOrderData.shipPolicies',
            'shipOrderData.shipBookings',
            'shipOrderData.shipBookings.clearanceData',
            'shipOrderData.shipContactData',
            // operating order and its related data
            'operatingOrder',
            'operatingOrder.torrentContainers',
            'vehicleDriverAssignments',
            'vehicleDriverAssignments.vehicle',
            'vehicleDriverAssignments.driver',
            'vehicleDriverAssignments.shipContainers',
            'user'
        ])->findOrFail($id);
        self::authorizeOrder(auth()->user(), $policy->ship_order_data_id);

        return response()->json($policy);
    }

    public function edit(string $id)
    {
        $policy = Policy::with(['shipOrderData', 'operatingOrder'])->findOrFail($id);
        self::authorizeOrder(auth()->user(), $policy->ship_order_data_id);
        return response()->json($policy);
    }

    /** Stop the request with a JSON response; inside a transaction this also rolls it back. */
    private static function fail(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], $status));
    }

    /** Covenant amounts are stored as floating point; read them as exact cents. */
    private static function covenantCents($amount): int
    {
        return \App\Services\SettlementCalculator::cents($amount);
    }

    private static function covenantReason(Policy $policy, bool $edited = false): string
    {
        return ($edited ? 'تعديل ' : '').'مصاريف العهدة لوثيقة رقم #'.$policy->policy_number;
    }

    /**
     * The ledger row holding this policy's covenant: linked by id, or (for rows
     * created before the link existed) by its original reason text.
     */
    private static function covenantDeduction(Policy $policy): ?TreasuryDeduction
    {
        return TreasuryDeduction::where('covenant_policy_id', $policy->id)->latest('id')->lockForUpdate()->first()
            ?? TreasuryDeduction::where('type', 'transport_receipt')
                ->whereNull('covenant_policy_id')
                ->whereIn('reason', [self::covenantReason($policy), self::covenantReason($policy, true)])
                ->latest('id')->lockForUpdate()->first();
    }

    private static function adjustBalance(\App\Models\Treasury $treasury, int $deltaCents): void
    {
        $balance = Money::cents($treasury->balance) + $deltaCents;
        if ($deltaCents < 0 && $balance < 0) {
            self::fail('الرصيد غير كافٍ في الخزينة', 400);
        }
        $treasury->update(['balance' => Money::decimal($balance)]);
    }

    private static function authorizeOrder($user, ?int $shipOrderDataId): void
    {
        ShipOrderData::authorizeVisible($user, $shipOrderDataId, 'view_any policies');
    }

    /** Load an assignment the current user may work on (through its policy's order). */
    private static function accessibleAssignment($assignmentId): VehicleDriverAssignment
    {
        $assignment = VehicleDriverAssignment::with('policy')->withCount('driverExtras')->findOrFail($assignmentId);
        abort_unless($assignment->policy, 404, 'البوليصة غير موجودة أو تم حذفها.');
        self::authorizeOrder(auth()->user(), $assignment->policy->ship_order_data_id);

        return $assignment;
    }

    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'ship_order_data_id' => 'sometimes|required|exists:ship_order_data,id',
            'operating_order_id' => 'sometimes|required|exists:operating_orders,id',
            'covenant_amount' => 'nullable|numeric|min:0',
            'policy_type' => 'sometimes|boolean',
            'policy_aging_date' => 'required_if:policy_type,true|nullable|string',
            'policy_loading_date' => 'required_if:policy_type,true|nullable|string|after_or_equal:policy_aging_date',
            'vehicle_driver_assignments' => 'sometimes|array|min:1|max:1', // one car per bill
            'vehicle_driver_assignments.*.vehicle_id' => 'required|exists:vehicles,id',
            'vehicle_driver_assignments.*.driver_id' => 'required|exists:drivers,id',
            'vehicle_driver_assignments.*.ship_container_ids' => 'required|array|min:1',
            'vehicle_driver_assignments.*.ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ]);
        $user = $request->user();

        $current = Policy::find($id);
        if (! $current) {
            return response()->json(['message' => 'Policy not found'], 404);
        }

        $policy = DB::transaction(function () use ($validated, $request, $id, $user, $current) {
            $oldOrderId = (int) $current->ship_order_data_id;
            $newOrderId = (int) ($validated['ship_order_data_id'] ?? $oldOrderId);
            $orderChanged = $oldOrderId !== $newOrderId;

            // Lock order used by every receipt flow: order(s), then policy, then treasury.
            ShipOrderData::whereKey(array_unique([$oldOrderId, $newOrderId]))->orderBy('id')->lockForUpdate()->get();
            $policy = Policy::lockForUpdate()->findOrFail($id);

            self::authorizeOrder($user, $oldOrderId);
            if ($orderChanged) {
                self::authorizeOrder($user, $newOrderId);
            }

            $oldCents = self::covenantCents($policy->covenant_amount);
            // covenant_amount is nullable, so only treat it as "changed" if the key was actually sent
            $newCents = array_key_exists('covenant_amount', $validated)
                ? self::covenantCents($validated['covenant_amount'])
                : $oldCents;

            if ($policy->settled && ($orderChanged || $newCents !== $oldCents
                || (isset($validated['vehicle_driver_assignments']) && $this->assignmentsChangeCars($policy, $validated['vehicle_driver_assignments'])))) {
                self::fail('لا يمكن تعديل الأمر أو العهدة أو السيارات لبوليصة تمت تصفيتها.', 409);
            }
            if ($orderChanged && $policy->transportReceipts()->exists()) {
                self::fail('A policy with receipt history cannot be moved to another order.', 409);
            }

            if ($orderChanged || $newCents !== $oldCents) {
                $deduction = self::covenantDeduction($policy);
                $oldTreasury = ShipOrderData::find($oldOrderId)?->treasuries()->lockForUpdate()->first();

                if ($orderChanged) {
                    // Refund the old treasury in full, then charge the new one.
                    if ($oldCents > 0) {
                        if ($oldTreasury) {
                            self::adjustBalance($oldTreasury, $oldCents);
                        }
                        $deduction?->delete();
                    }
                    $newTreasury = ShipOrderData::find($newOrderId)?->treasuries()->lockForUpdate()->first();
                    if ($newCents > 0 && $newTreasury) {
                        self::adjustBalance($newTreasury, -$newCents);
                        $newTreasury->deductions()->create([
                            'user_id' => $user->id,
                            'amount' => Money::decimal($newCents),
                            'reason' => self::covenantReason($policy),
                            'type' => 'transport_receipt',
                            'covenant_policy_id' => $policy->id,
                        ]);
                    }
                } elseif ($oldTreasury) {
                    // Same order: apply only the difference.
                    self::adjustBalance($oldTreasury, $oldCents - $newCents);

                    if ($newCents <= 0) {
                        $deduction?->delete();
                    } elseif ($deduction) {
                        $deduction->update([
                            'amount' => Money::decimal($newCents),
                            'user_id' => $user->id,
                            'reason' => self::covenantReason($policy, true),
                            'covenant_policy_id' => $policy->id,
                        ]);
                    } else {
                        $oldTreasury->deductions()->create([
                            'user_id' => $user->id,
                            'amount' => Money::decimal($newCents),
                            'reason' => self::covenantReason($policy),
                            'type' => 'transport_receipt',
                            'covenant_policy_id' => $policy->id,
                        ]);
                    }
                }
            }

            $policy->update($request->only([
                'ship_order_data_id',
                'operating_order_id',
                'covenant_amount',
                'policy_type',
                'policy_aging_date',
                'policy_loading_date',
            ]));

            if (isset($validated['vehicle_driver_assignments'])) {
                $this->syncAssignments($policy, $validated['vehicle_driver_assignments']);
            }

            return $policy;
        }, 3);

        return response()->json([
            'message' => 'Policy updated successfully',
            'policy' => $policy->load(['shipOrderData', 'operatingOrder', 'vehicleDriverAssignments.vehicle', 'vehicleDriverAssignments.driver', 'vehicleDriverAssignments.shipContainers', 'user']),
        ]);
    }

    /** True when the set of (car, driver) pairs on the policy would change. */
    private function assignmentsChangeCars(Policy $policy, array $incoming): bool
    {
        $pair = fn ($vehicleId, $driverId) => (int) $vehicleId.':'.(int) $driverId;
        $current = $policy->vehicleDriverAssignments()->get()->map(fn ($a) => $pair($a->vehicle_id, $a->driver_id))->sort()->values()->all();
        $next = collect($incoming)->map(fn ($a) => $pair($a['vehicle_id'], $a['driver_id']))->sort()->values()->all();

        return $current !== $next;
    }

    /**
     * Update the policy's car assignments in place instead of deleting and
     * recreating them: deleting an assignment cascades to its driver additions
     * (اضافات السائقين) and loses them. Existing rows are matched by car and
     * driver; only rows that are no longer used are removed, and never when they
     * still carry driver additions.
     */
    private function syncAssignments(Policy $policy, array $incoming): void
    {
        $pool = $policy->vehicleDriverAssignments()->withCount('driverExtras')->get()->keyBy('id');

        foreach ($incoming as $data) {
            $vehicleId = (int) $data['vehicle_id'];
            $driverId = (int) $data['driver_id'];

            $match = $pool->first(fn ($a) => (int) $a->vehicle_id === $vehicleId && (int) $a->driver_id === $driverId)
                ?? $pool->first(fn ($a) => (int) $a->vehicle_id === $vehicleId)
                ?? $pool->first(fn ($a) => (int) $a->driver_id === $driverId)
                ?? $pool->first(fn ($a) => $a->driver_extras_count === 0);

            if ($match) {
                $pool->forget($match->id);
                if ($match->driver_extras_count > 0 && (int) $match->driver_id !== $driverId) {
                    self::fail('لا يمكن تغيير سائق له إضافات مسجلة على هذه البوليصة. احذف الإضافات أولاً.', 409);
                }
                $match->update(['vehicle_id' => $vehicleId, 'driver_id' => $driverId]);
                $match->syncShipContainers($data['ship_container_ids']);
            } else {
                VehicleDriverAssignment::create([
                    'vehicle_id' => $vehicleId,
                    'driver_id' => $driverId,
                    'policy_id' => $policy->id,
                ])->syncShipContainers($data['ship_container_ids']);
            }
        }

        foreach ($pool as $unused) {
            if ($unused->driver_extras_count > 0) {
                self::fail('لا يمكن إزالة سيارة لها إضافات سائق مسجلة. احذف الإضافات أولاً.', 409);
            }
            $unused->delete();
        }
    }

    public function destroy(string $id)
    {
        $user = auth()->user();
        if (!$user->hasRole('admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $policy = Policy::find($id);
        if (!$policy) {
            return response()->json(['message' => 'البوليصة غير موجودة أو تم حذفها بالفعل.'], 404);
        }
        try {
            DB::beginTransaction();
            // Lock order used by every receipt flow: order, then policy/receipts, then treasury.
            ShipOrderData::lockForUpdate()->find($policy->ship_order_data_id);
            $policy = Policy::lockForUpdate()->find($id);
            if (!$policy) {
                DB::rollBack();
                return response()->json(['message' => 'البوليصة غير موجودة أو تم حذفها بالفعل.'], 404);
            }

            // Delete the policy's transport receipts together with it: each active receipt is
            // reversed into the treasury it was charged to, then cancelled (hidden from lists).
            $receipts = TransportReceipt::where('policy_id', $policy->id)
                ->whereNull('cancelled_at')->whereNull('migrated_to_order_receipt_at')
                ->lockForUpdate()->get();
            if ($receipts->isNotEmpty() && $policy->settled) {
                DB::rollBack();
                return response()->json(['message' => 'لا يمكن حذف بوليصة تمت تصفيتها ولها إيصالات نقل.'], 409);
            }
            if ($receipts->contains(fn ($receipt) => !$receipt->treasury_id)) {
                DB::rollBack();
                return response()->json(['message' => 'للبوليصة إيصال نقل قديم غير مرتبط بخزنة، ويجب تسويته يدوياً قبل الحذف.'], 409);
            }
            $reversedCents = 0;
            foreach ($receipts as $receipt) {
                $cents = array_sum(array_map(fn ($value) => Money::cents($value), $receipt->only(TransportReceipt::EXPENSE_FIELDS)));
                Money::post($receipt->treasury_id, -$cents, $user, ['transport_receipt_id' => $receipt->id, 'type' => 'transport_receipt_reversal'],
                    'إلغاء إيصال النقل #'.$receipt->id.' بسبب حذف البوليصة #'.$policy->policy_number);
                $receipt->update(['cancelled_at' => now(), 'cancelled_by' => $user->id,
                    'cancellation_reason' => 'حذف البوليصة #'.$policy->policy_number]);
                $reversedCents += $cents;
            }

            $treasury = $policy->shipOrderData->treasuries()->lockForUpdate()->first();
            // Refund covenant amount to treasury if applicable (cents, no float math)
            $covenantCents = self::covenantCents($policy->covenant_amount);
            if ($treasury && $covenantCents > 0) {
                $treasury->update(['balance' => Money::decimal(self::covenantCents($treasury->balance) + $covenantCents)]);
                $treasury->deductions()->create([
                    'user_id' => $policy->user_id,
                    'amount' => Money::decimal($covenantCents),
                    'reason' => 'Refund for deleted policy #' . $policy->policy_number,
                    'type' => 'refund',
                ]);
            }
            // Delete related vehicle driver assignments first
            $policy->vehicleDriverAssignments()->delete();

            // Delete the policy
            $policy->delete();

            DB::commit();
            return response()->json([
                'message' => 'Policy and related vehicle assignments deleted successfully',
                'reversed_receipts' => $receipts->count(),
                'reversed_amount' => Money::decimal($reversedCents),
            ]);
        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage() ?: 'غير مصرح بهذه العملية.'], $e->getStatusCode());
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Policy delete failed', ['policy_id' => $id, 'message' => $e->getMessage()]);
            return response()->json([
                'error' => 'Failed to delete policy',
                'message' => 'تعذر حذف البوليصة، لم يتم تنفيذ أي تغيير. حاول مرة أخرى.',
            ], 500);
        }
    }

    public function getAssignmentByShipOrderAndPolicy($shipOrderId, $policyId)
    {
        self::authorizeOrder(auth()->user(), (int) $shipOrderId);
        $assignment = VehicleDriverAssignment::whereHas('policy', function ($query) use ($policyId) {
            $query->where('id', $policyId);
        })->whereHas('policy.shipOrderData', function ($query) use ($shipOrderId) {
            $query->where('id', $shipOrderId);
        })->with(['vehicle', 'driver', 'shipContainers'])->first();

        if (!$assignment) {
            return response()->json([
                'message' => 'No assignment found for the given ship order and policy'
            ], 404);
        }

        return response()->json($assignment);
    }
    public function generatePolicyNumber()
    {
        $policyNumber = Policy::generatePolicyNumber();
        return response()->json([
            'policy_number' => $policyNumber
        ]);
    }

    public function getByShipOrderData($shipOrderDataId)
    {
        $shipOrderData = ShipOrderData::with(['policies' => function ($query) {
            $query->with([
                'operatingOrder',
                'vehicleDriverAssignments.vehicle',
                'vehicleDriverAssignments.driver',
                'vehicleDriverAssignments.shipContainers',
                'user'
            ]);
        }])->findOrFail($shipOrderDataId);
        self::authorizeOrder(auth()->user(), $shipOrderData->id);

        return response()->json([
            'ship_order_data' => $shipOrderData,
            'policies' => $shipOrderData->policies,
            'remaining_slots' => $shipOrderData->remainingPolicySlots(),
            'can_create_more' => $shipOrderData->canCreateMorePolicies()
        ]);
    }

    public function addVehicleAssignment(Request $request, $policyId)
    {
        $validated = $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'driver_id' => 'required|exists:drivers,id',
            'ship_container_ids' => 'required|array|min:1',
            'ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ]);

        $policy = Policy::findOrFail($policyId);
        self::authorizeOrder($request->user(), $policy->ship_order_data_id);
        if ($policy->settled) {
            return response()->json(['message' => 'لا يمكن تعديل سيارات بوليصة تمت تصفيتها.'], 409);
        }

        if ($policy->vehicleDriverAssignments()->exists()) {
            return response()->json([
                'message' => '
                لا يُسمح بربط أكثر من مركبة واحدة بالوثيقة الواحدة.
                '
            ], 422);
        }

        $assignment = VehicleDriverAssignment::create([
            'vehicle_id' => $validated['vehicle_id'],
            'driver_id' => $validated['driver_id'],
            'policy_id' => $policy->id,
        ]);

        // Attach multiple ship containers to the assignment
        $assignment->syncShipContainers($validated['ship_container_ids']);

        return response()->json([
            'message' => 'Vehicle assignment added successfully with containers',
            'assignment' => $assignment->load(['vehicle', 'driver', 'shipContainers'])
        ], 201);
    }

    public function removeVehicleAssignment($assignmentId)
    {
        $assignment = self::accessibleAssignment($assignmentId);
        if ($assignment->policy->settled) {
            return response()->json(['message' => 'لا يمكن تعديل سيارات بوليصة تمت تصفيتها.'], 409);
        }
        if ($assignment->driver_extras_count > 0) {
            // Deleting the assignment would also delete these driver additions.
            return response()->json(['message' => 'لا يمكن إزالة سيارة لها إضافات سائق مسجلة. احذف الإضافات أولاً.'], 409);
        }
        $assignment->delete();

        return response()->json([
            'message' => 'Vehicle assignment removed successfully'
        ]);
    }

    public function updateVehicleAssignment(Request $request, $assignmentId)
    {
        $validated = $request->validate([
            'vehicle_id' => 'sometimes|required|exists:vehicles,id',
            'driver_id' => 'sometimes|required|exists:drivers,id',
            'ship_container_ids' => 'sometimes|required|array|min:1',
            'ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ]);

        $assignment = self::accessibleAssignment($assignmentId);

        // Update assignment basic fields
        $assignmentData = $request->only(['vehicle_id', 'driver_id']);
        $carChanges = isset($assignmentData['vehicle_id']) && (int) $assignmentData['vehicle_id'] !== (int) $assignment->vehicle_id;
        $driverChanges = isset($assignmentData['driver_id']) && (int) $assignmentData['driver_id'] !== (int) $assignment->driver_id;
        if ($assignment->policy->settled && ($carChanges || $driverChanges)) {
            return response()->json(['message' => 'لا يمكن تعديل سيارات بوليصة تمت تصفيتها.'], 409);
        }
        if ($driverChanges && $assignment->driver_extras_count > 0) {
            return response()->json(['message' => 'لا يمكن تغيير سائق له إضافات مسجلة على هذه البوليصة. احذف الإضافات أولاً.'], 409);
        }
        if (!empty($assignmentData)) {
            $assignment->update($assignmentData);
        }

        // Update ship containers if provided
        if (isset($validated['ship_container_ids'])) {
            $assignment->syncShipContainers($validated['ship_container_ids']);
        }

        return response()->json([
            'message' => 'Vehicle assignment updated successfully',
            'assignment' => $assignment->load(['vehicle', 'driver', 'shipContainers'])
        ]);
    }

    // New helper functions for container management
    public function addContainersToAssignment(Request $request, $assignmentId)
    {
        $validated = $request->validate([
            'ship_container_ids' => 'required|array|min:1',
            'ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ]);

        $assignment = self::accessibleAssignment($assignmentId);
        $assignment->attachShipContainers($validated['ship_container_ids']);

        return response()->json([
            'message' => 'Containers added to assignment successfully',
            'assignment' => $assignment->load(['vehicle', 'driver', 'shipContainers'])
        ]);
    }

    public function removeContainersFromAssignment(Request $request, $assignmentId)
    {
        $validated = $request->validate([
            'ship_container_ids' => 'required|array|min:1',
            'ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ]);

        $assignment = self::accessibleAssignment($assignmentId);
        $assignment->detachShipContainers($validated['ship_container_ids']);

        return response()->json([
            'message' => 'Containers removed from assignment successfully',
            'assignment' => $assignment->load(['vehicle', 'driver', 'shipContainers'])
        ]);
    }
}
