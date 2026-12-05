<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Office-owned cars stored the office as free text, so "مكتب النور" and "مكتب النور "
 * counted as two offices. This adds an offices table and vehicles.office_id, filled from
 * the existing names with surrounding and repeated spaces ignored. vehicles.office_name
 * is kept unchanged (reports and filters still read it). Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('offices')) {
            Schema::create('offices', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('vehicles', 'office_id')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->foreignId('office_id')->nullable()->after('office_name')->constrained('offices')->restrictOnDelete();
            });
        }

        $officeIds = [];
        foreach (DB::table('vehicles')->whereNull('office_id')->whereNotNull('office_name')->select('id', 'office_name')->cursor() as $vehicle) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $vehicle->office_name));
            if ($name === '') {
                continue;
            }
            $officeIds[$name] ??= DB::table('offices')->where('name', $name)->value('id')
                ?? DB::table('offices')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('vehicles')->where('id', $vehicle->id)->update(['office_id' => $officeIds[$name]]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vehicles', 'office_id')) {
            Schema::table('vehicles', fn (Blueprint $table) => $table->dropConstrainedForeignId('office_id'));
        }
        Schema::dropIfExists('offices');
    }
};
