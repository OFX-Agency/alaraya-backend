<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTreasuryRequest;
use App\Http\Requests\UpdateTreasuryRequest;
use App\Models\Treasury;
use App\Models\TreasuryTransactions;
use App\Services\ReceiptAccounting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TreasuryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        return response()->json(Treasury::visibleTo($request->user())->get());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreTreasuryRequest $request)
    {
        $validatedData = $request->validated();
        $validatedData['balance'] = $validatedData['balance'] ?? 0;

        $treasury = DB::transaction(function () use ($validatedData) {
            // Ensure only one main treasury exists
            if ($validatedData['is_main']) {
                Treasury::where('is_main', true)->update(['is_main' => false]);
            }

            $treasury = Treasury::create($validatedData);

            // Record the opening balance in the ledger so the balance can be reconciled.
            if (ReceiptAccounting::cents($treasury->balance ?? 0) > 0) {
                TreasuryTransactions::create([
                    'user_id' => auth()->id(),
                    'receivable_id' => $treasury->id,
                    'payable_id' => $treasury->id,
                    'amount' => $treasury->balance,
                    'description' => 'رصيد افتتاحي',
                ]);
            }

            return $treasury;
        });

        return response()->json($treasury, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Treasury $treasury)
    {
        $user = $request->user();
        if (! $user->can('view_any treasury')) {
            ReceiptAccounting::authorizeTreasury($user, $treasury->id);
        }

        // The latest shift is always included, so the open/closed status does not depend on the dates shown.
        $treasury->setRelation('lastShift', $treasury->shiftHandles()->with('user')->latest('id')->first());

        // ?summary=1: balance and details only (the main treasury page shows no history).
        if ($request->boolean('summary')) {
            return response()->json($treasury);
        }

        // Each history list can be limited to a date range (from/to as YYYY-MM-DD). The server
        // runs in UTC, so the range is widened by a day on each side; the app then trims it to
        // the user's local dates. A list without dates is returned in full, as before.
        $inRange = function (string $prefix) use ($request) {
            $from = $request->date("{$prefix}_from");
            $to = $request->date("{$prefix}_to");

            return function ($query) use ($from, $to) {
                if ($from) {
                    $query->where('created_at', '>=', $from->copy()->subDay()->startOfDay());
                }
                if ($to) {
                    $query->where('created_at', '<=', $to->copy()->addDay()->endOfDay());
                }
                $query->orderByDesc('id');
            };
        };

        $treasury->load([
            'receivableTransactions' => $inRange('transactions'),
            'payableTransactions' => $inRange('transactions'),
            'deductions' => $inRange('deductions'),
            'shiftHandles' => fn ($q) => $inRange('shifts')($q->with('user')),
        ]);

        return response()->json($treasury);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateTreasuryRequest $request, Treasury $treasury)
    {
        $validatedData = $request->validated();

        DB::transaction(function () use ($validatedData, $treasury) {
            // Ensure only one main treasury exists
            if ($validatedData['is_main']) {
                Treasury::where('is_main', true)->where('id', '!=', $treasury->id)->update(['is_main' => false]);
            }
            $treasury->update($validatedData);
        });

        return response()->json($treasury);
    }

    /**
     * Remove the specified resource from storage.
     *
     * A treasury with any ledger history is kept: deleting it would cascade and
     * erase its transfers, deductions and shift records.
     */
    public function destroy(Request $request, Treasury $treasury)
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        if ($treasury->hasLedgerHistory()) {
            return response()->json([
                'message' => 'لا يمكن حذف خزنة لها حركات مالية مسجلة. يمكنك إعادة تسميتها بدلاً من حذفها.',
            ], 409);
        }

        $treasury->delete();

        return response()->json(['message' => 'Treasury deleted successfully']);
    }
}
