<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invite codes (25 Nov 2026, "Option C"): the office makes a code and a link
 * for a child's app grown-up and hands it over itself — by message, in
 * person, on a printed slip. No text is needed, so a family with no usable
 * cell number can still join.
 *
 * A code is a row of parent_invites like a texted link, with kind 'code':
 *   code_hash    HMAC of the 8-character code — how a typed code finds its row;
 *   code_secret  the code itself, encrypted, so "Show code" can show it again;
 *   token_secret the link's token, encrypted, for the same reason (token_hash
 *                stays the lookup, as for a texted link);
 *   attempts     wrong codes typed against this link — locked at ten.
 * phone is blank for a code: it goes to no number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parent_invites', function (Blueprint $table) {
            $table->string('kind', 8)->default('text')->after('person_id');
            $table->char('code_hash', 64)->nullable()->unique()->after('token_hash');
            $table->text('code_secret')->nullable()->after('code_hash');
            $table->text('token_secret')->nullable()->after('code_secret');
            $table->unsignedSmallInteger('attempts')->default(0)->after('resend_count');
            $table->string('phone', 20)->nullable()->change();

            $table->index(['kind', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('parent_invites', function (Blueprint $table) {
            $table->dropIndex(['kind', 'expires_at']);
            $table->dropUnique(['code_hash']);
            $table->dropColumn(['kind', 'code_hash', 'code_secret', 'token_secret', 'attempts']);
        });
    }
};
