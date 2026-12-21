<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Today's workspace picked at the staff time clock (Dec 2026): a role_logs row
 * written by the kiosk says so, and signing in that day goes straight there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('role_logs') && ! Schema::hasColumn('role_logs', 'source')) {
            Schema::table('role_logs', function (Blueprint $table) {
                $table->string('source', 10)->nullable()->after('role');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('role_logs', 'source')) {
            Schema::table('role_logs', function (Blueprint $table) {
                $table->dropColumn('source');
            });
        }
    }
};
