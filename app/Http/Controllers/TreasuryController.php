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

        $treasury->load('receivableTransactions', 'payableTransactions', 'deductions', 'shiftHandles', 'shiftHandles.user');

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
