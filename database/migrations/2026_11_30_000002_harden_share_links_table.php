<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - `body` becomes TEXT so report parameters are never cut off at 255 characters
 *   (widening only, existing values are kept as they are).
 * - `expires_at` is added as nullable: existing links keep working, new links expire.
 * Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('share_links', 'expires_at')) {
            Schema::table('share_links', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable()->after('body');
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE share_links MODIFY body TEXT NOT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('share_links', 'expires_at')) {
            Schema::table('share_links', function (Blueprint $table) {
                $table->dropColumn('expires_at');
            });
        }
        // `body` stays TEXT: shrinking it back could truncate stored links.
    }
};
