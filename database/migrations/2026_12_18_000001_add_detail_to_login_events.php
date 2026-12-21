<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B-34 follow-up (Dec 2026): admin access given or removed is a row in Login
 * history, and the row says from what to what ("Teacher → Director").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('login_events', function (Blueprint $table) {
            $table->string('detail', 120)->nullable()->after('method');
        });
    }

    public function down(): void
    {
        Schema::table('login_events', function (Blueprint $table) {
            $table->dropColumn('detail');
        });
    }
};
