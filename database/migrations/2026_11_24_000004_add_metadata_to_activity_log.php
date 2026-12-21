<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The details behind an activity line, for the parent onboarding events
 * (invite sent or resent, parent linked, unlinked or edited, primary
 * changed, call or text tapped, contact note saved): which child, which
 * parent, which invite. Never a phone number in full, never a token.
 *
 * The audit trail stays the one activity_log table the office already
 * reads, rather than a second log beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->json('metadata')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropColumn('metadata');
        });
    }
};
