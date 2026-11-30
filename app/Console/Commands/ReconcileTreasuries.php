<?php

namespace App\Console\Commands;

use App\Models\Treasury;
use App\Services\ReceiptAccounting as Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only check that every treasury balance matches its ledger, and that no
 * policy has more than one covenant row. Run it after deploying and after any
 * data import. It never changes data.
 *
 * Ledger = money received (deposits, opening balances, incoming transfers)
 *        - outgoing transfers - signed deductions (receipts, covenants, expenses; refunds are negative).
 * Treasuries created before opening balances were recorded show that opening
 * balance as the difference.
 */
class ReconcileTreasuries extends Command
{
    protected $signature = 'treasury:reconcile';

    protected $description = 'Compare each treasury balance with its ledger and list duplicate covenant rows (read-only).';

    public function handle(): int
    {
        $rows = [];
        $mismatches = 0;

        foreach (Treasury::orderBy('id')->get() as $treasury) {
            $received = $this->sumCents(DB::table('treasury_transactions')->where('receivable_id', $treasury->id));
            $sent = $this->sumCents(DB::table('treasury_transactions')->where('payable_id', $treasury->id)->whereColumn('payable_id', '!=', 'receivable_id'));
            $deducted = $this->sumCents(DB::table('treasury_deductions')->where('treasury_id', $treasury->id)->where(fn ($q) => $q->where('type', '!=', 'refund')->orWhereNull('type')));
            $refunded = $this->sumCents(DB::table('treasury_deductions')->where('treasury_id', $treasury->id)->where('type', 'refund'));

            $ledger = $received - $sent - $deducted + $refunded;
            $balance = Money::cents(number_format((float) $treasury->balance, 2, '.', ''));
            $difference = $balance - $ledger;
            $mismatches += $difference !== 0 ? 1 : 0;

            $rows[] = [$treasury->id, $treasury->name, Money::decimal($balance), Money::decimal($ledger), Money::decimal($difference)];
        }

        $this->table(['ID', 'Treasury', 'Balance', 'Ledger', 'Difference'], $rows);

        $duplicates = DB::table('treasury_deductions')
            ->select('covenant_policy_id', DB::raw('COUNT(*) AS copies'), DB::raw('SUM(amount) AS total'))
            ->whereNotNull('covenant_policy_id')
            ->groupBy('covenant_policy_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $this->warn('Policies with more than one covenant row (review by hand):');
            $this->table(['Policy ID', 'Rows', 'Total'], $duplicates->map(fn ($d) => [$d->covenant_policy_id, $d->copies, $d->total])->all());
        }

        $this->line($mismatches === 0 && $duplicates->isEmpty()
            ? 'All treasuries match their ledger.'
            : "{$mismatches} treasury balance(s) differ from the ledger. Differences on old treasuries are usually their unrecorded opening balance.");

        return self::SUCCESS;
    }

    private function sumCents($query): int
    {
        return $query->pluck('amount')->sum(fn ($amount) => Money::cents(number_format((float) $amount, 2, '.', '')));
    }
}
