<?php

namespace App\Http\Controllers;

use App\Models\Treasury;
use App\Models\TreasuryDeduction;
use App\Models\TreasuryShiftHandle;
use App\Models\TreasuryTransactions;
use App\Services\ReceiptAccounting as Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TreasuryOperationsController extends Controller
{
    /**
     * Deduction types written by the system (receipts, settlements, refunds).
     * They can only change through their own workflow, never by hand.
     */
    private const SYSTEM_TYPE_PREFIXES = ['order_receipt', 'transport_receipt', 'refund'];

    private static function isSystemType(?string $type): bool
    {
        foreach (self::SYSTEM_TYPE_PREFIXES as $prefix) {
            if (str_starts_with($type ?? '', $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function isSystemDeduction(TreasuryDeduction $deduction): bool
    {
        return $deduction->order_receipt_id || $deduction->transport_receipt_id || self::isSystemType($deduction->type);
    }

    private static function manualTypeRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) {
            if (self::isSystemType((string) $value)) {
                $fail('نوع الخصم غير مسموح.');
            }
        };
    }

    /**
     * Admin, or a user explicitly granted the permission. Deposits and transfers
     * always use the main treasury, so the permission itself is the access rule
     * (it matches what the screen shows); membership of the main treasury is not required.
     */
    private static function authorizePermission($user, string $permission): void
    {
        abort_unless($user->hasRole('admin') || $user->can($permission), 403, 'ليس لديك صلاحية لتنفيذ هذه العملية.');
    }

    /**
     * Deposit amount into the main treasury.
     */
    public function deposit(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'description' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($request) {
            $mainTreasury = Treasury::where('is_main', true)->lockForUpdate()->firstOrFail();
            self::authorizePermission($request->user(), 'deposit treasury');

            $cents = Money::cents($request->input('amount'));
            $transaction = TreasuryTransactions::create([
                'user_id' => $request->user()->id,
                'receivable_id' => $mainTreasury->id,
                'payable_id' => $mainTreasury->id,
                'amount' => Money::decimal($cents),
                'description' => $request->input('description') ?: 'Deposit to main treasury',
            ]);

            $mainTreasury->update(['balance' => Money::decimal(Money::cents($mainTreasury->balance) + $cents)]);

            return response()->json(['message' => 'Deposit successful', 'transaction' => $transaction], 201);
        }, 3);
    }

    /**
     * Send amount from the main treasury to another treasury.
     */
    public function send(Request $request)
    {
        $validatedData = $request->validate([
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'receivable_id' => 'required|exists:treasuries,id',
            'description' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($validatedData, $request) {
            $mainTreasury = Treasury::where('is_main', true)->lockForUpdate()->firstOrFail();
            self::authorizePermission($request->user(), 'transfer treasury');

            if ((int) $validatedData['receivable_id'] === $mainTreasury->id) {
                return response()->json(['error' => 'Cannot transfer to the main treasury'], 400);
            }
            $receivableTreasury = Treasury::lockForUpdate()->findOrFail($validatedData['receivable_id']);

            $cents = Money::cents($validatedData['amount']);
            $mainBalance = Money::cents($mainTreasury->balance);
            if ($mainBalance < $cents) {
                return response()->json(['error' => 'Insufficient balance in the main treasury'], 400);
            }

            $transaction = TreasuryTransactions::create([
                'user_id' => $request->user()->id,
                'receivable_id' => $receivableTreasury->id,
                'payable_id' => $mainTreasury->id,
                'amount' => Money::decimal($cents),
                'description' => $validatedData['description'] ?? 'Transfer from main treasury',
            ]);

            $mainTreasury->update(['balance' => Money::decimal($mainBalance - $cents)]);
            $receivableTreasury->update(['balance' => Money::decimal(Money::cents($receivableTreasury->balance) + $cents)]);

            return response()->json(['message' => 'Transfer successful', 'transaction' => $transaction], 201);
        }, 3);
    }

    /**
     *  Deduct amount from sub-treasury with type and reason.
     */
    public function deduction(Request $request)
    {
        $validatedData = $request->validate([
            'treasury_id' => 'required|exists:treasuries,id',
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'reason' => 'nullable|string|max:255',
            'type' => ['required', 'string', 'max:255', self::manualTypeRule()],
        ]);

        return DB::transaction(function () use ($validatedData, $request) {
            Money::authorizeTreasury($request->user(), (int) $validatedData['treasury_id']);
            $treasury = Treasury::lockForUpdate()->findOrFail($validatedData['treasury_id']);

            $cents = Money::cents($validatedData['amount']);
            $balance = Money::cents($treasury->balance);
            if ($balance < $cents) {
                return response()->json(['error' => 'Insufficient balance in the treasury'], 400);
            }

            $deduction = TreasuryDeduction::create([
                'user_id' => $request->user()->id,
                'treasury_id' => $treasury->id,
                'amount' => Money::decimal($cents),
                'reason' => $validatedData['reason'] ?? 'Deduction from treasury',
                'type' => $validatedData['type'],
            ]);

            $treasury->update(['balance' => Money::decimal($balance - $cents)]);

            return response()->json(['message' => 'Deduction successful', 'deduction' => $deduction], 201);
        }, 3);
    }

    public function updateDeduction(Request $request, $id)
    {
        $validatedData = $request->validate([
            'treasury_id' => 'required|exists:treasuries,id',
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'reason' => 'nullable|string|max:255',
            'type' => ['required', 'string', 'max:255', self::manualTypeRule()],
        ]);

        return DB::transaction(function () use ($validatedData, $request, $id) {
            $deduction = TreasuryDeduction::lockForUpdate()->findOrFail($id);
            if (self::isSystemDeduction($deduction)) {
                return response()->json(['message' => 'لا يمكن تعديل حركة أنشأها النظام. استخدم شاشة الإيصال أو البوليصة.'], 409);
            }

            $user = $request->user();
            Money::authorizeTreasury($user, (int) $deduction->treasury_id);
            Money::authorizeTreasury($user, (int) $validatedData['treasury_id']);

            // Lock both treasuries in id order to avoid deadlocks.
            $ids = collect([$deduction->treasury_id, (int) $validatedData['treasury_id']])->unique()->sort()->values();
            $treasuries = Treasury::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $oldTreasury = $treasuries[$deduction->treasury_id];
            $newTreasury = $treasuries[(int) $validatedData['treasury_id']];

            $balances = $treasuries->map(fn ($t) => Money::cents($t->balance));
            $newCents = Money::cents($validatedData['amount']);

            // Reverse the old deduction, then apply the new one.
            $balances[$oldTreasury->id] += Money::cents($deduction->amount);
            if ($balances[$newTreasury->id] < $newCents) {
                return response()->json(['error' => 'Insufficient balance in the treasury'], 400);
            }
            $balances[$newTreasury->id] -= $newCents;

            foreach ($treasuries as $treasury) {
                $treasury->update(['balance' => Money::decimal($balances[$treasury->id])]);
            }

            $deduction->update([
                'treasury_id' => $newTreasury->id,
                'amount' => Money::decimal($newCents),
                'reason' => $validatedData['reason'] ?? $deduction->reason,
                'type' => $validatedData['type'],
            ]);

            return response()->json(['message' => 'Deduction updated successfully', 'deduction' => $deduction], 200);
        }, 3);
    }

    public function destroyDeduction(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $deduction = TreasuryDeduction::lockForUpdate()->findOrFail($id);
            // Refunds added money; "restoring" them would credit the treasury a second time.
            if (self::isSystemDeduction($deduction)) {
                return response()->json(['message' => 'لا يمكن حذف حركة أنشأها النظام. استخدم شاشة الإيصال أو البوليصة.'], 409);
            }
            Money::authorizeTreasury($request->user(), (int) $deduction->treasury_id);

            $treasury = Treasury::lockForUpdate()->findOrFail($deduction->treasury_id);
            $treasury->update(['balance' => Money::decimal(Money::cents($treasury->balance) + Money::cents($deduction->amount))]);
            $deduction->delete();

            return response()->json(['message' => 'Deduction deleted successfully'], 200);
        }, 3);
    }

    /**
     * Open or close a shift on a treasury.
     */
    public function shiftHandle(Request $request)
    {
        $validatedData = $request->validate([
            'treasury_id' => 'required|exists:treasuries,id',
            'action' => 'required|in:open,close',
        ]);

        Money::authorizeTreasury($request->user(), (int) $validatedData['treasury_id']);
        $treasury = Treasury::findOrFail($validatedData['treasury_id']);

        $shiftHandle = TreasuryShiftHandle::create([
            'treasury_id' => $treasury->id,
            'user_id' => $request->user()->id,
            'amount' => $treasury->balance ?? 0,
            'action' => $validatedData['action'],
        ]);

        return response()->json(['message' => 'Shift assigned successfully', 'shift_handle' => $shiftHandle], 201);
    }
}
