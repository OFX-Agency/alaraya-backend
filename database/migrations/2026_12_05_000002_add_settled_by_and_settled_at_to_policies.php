<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * policies.settled_user is both a column and a relation name on the model, so the
 * relation overwrites the column in API responses. New columns with clear names:
 * settled_by_id (who settled the bill) and settled_at (when). They are filled from
 * settled_user and clearance_date; settled_user is kept and still written, so nothing
 * that reads it breaks. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            if (! Schema::hasColumn('policies', 'settled_by_id')) {
                $table->foreignId('settled_by_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('policies', 'settled_at')) {
                $table->timestamp('settled_at')->nullable();
            }
        });

        DB::table('policies')->whereNull('settled_by_id')->whereNotNull('settled_user')
            ->update(['settled_by_id' => DB::raw('settled_user')]);
        // Settlement sets clearance_date to the settlement day; the exact time was not kept.
        DB::table('policies')->where('settled', true)->whereNull('settled_at')->whereNotNull('clearance_date')
            ->update(['settled_at' => DB::raw('clearance_date')]);
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            if (Schema::hasColumn('policies', 'settled_by_id')) {
                $table->dropConstrainedForeignId('settled_by_id');
            }
            if (Schema::hasColumn('policies', 'settled_at')) {
                $table->dropColumn('settled_at');
            }
        });
    }
};
