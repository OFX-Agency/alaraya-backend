<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Covenant (العهدة) deductions were found again by matching their reason text,
 * which broke after the first edit renamed the reason and produced duplicate rows.
 * This adds a nullable link to the policy and fills it for existing rows by
 * reading the policy number from the reason. Existing data is not changed
 * otherwise; rows that cannot be matched simply stay unlinked. Idempotent.
 */
return new class extends Migration
{
    private const REASON_PATTERN = '/^(?:تعديل )?مصاريف العهدة لوثيقة رقم #(.+)$/u';

    public function up(): void
    {
        if (! Schema::hasColumn('treasury_deductions', 'covenant_policy_id')) {
            Schema::table('treasury_deductions', function (Blueprint $table) {
                $table->foreignId('covenant_policy_id')->nullable()->after('transport_receipt_id')
                    ->constrained('policies')->nullOnDelete();
            });
        }

        DB::table('treasury_deductions')
            ->whereNull('covenant_policy_id')
            ->where('type', 'transport_receipt')
            ->whereNull('transport_receipt_id')
            ->where('reason', 'like', '%مصاريف العهدة لوثيقة رقم #%')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                $numbers = [];
                foreach ($rows as $row) {
                    if (preg_match(self::REASON_PATTERN, trim((string) $row->reason), $match)) {
                        $numbers[$row->id] = trim($match[1]);
                    }
                }
                $policyIds = DB::table('policies')->whereIn('policy_number', array_unique($numbers))->pluck('id', 'policy_number');
                foreach ($numbers as $deductionId => $number) {
                    if (isset($policyIds[$number])) {
                        DB::table('treasury_deductions')->where('id', $deductionId)->update(['covenant_policy_id' => $policyIds[$number]]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('treasury_deductions', 'covenant_policy_id')) {
            Schema::table('treasury_deductions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('covenant_policy_id');
            });
        }
    }
};
