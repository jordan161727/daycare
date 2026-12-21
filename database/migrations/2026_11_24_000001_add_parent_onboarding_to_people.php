<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parent onboarding, step 1 (24 Nov 2026): where a parent is with the app,
 * and what each link says about them for one child.
 *
 * Parents stay in people and child_people — the parent app already signs in
 * against them — so a parent shared by two siblings is still one record.
 *
 * people.app_status: not_invited / invited / active. "Expired" is never
 * stored: it is "invited" whose newest invite has run out (ParentInvite).
 * app_activated_at is set the first time the parent signs in to the app.
 *
 * child_people:
 *  - is_primary: the one person to call first for this child. One a child,
 *    kept so by App\Services\ParentOnboarding in the same transaction.
 *    Separate from priority, which is the emergency list's order.
 *  - can_view_in_app: whether the parent app shows this child to them.
 *  - custody_notes: free text for the office.
 *
 * Nothing existing is changed: every parent starts "not invited", every link
 * not primary and visible in the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->string('app_status', 12)->default('not_invited');
            $table->timestamp('app_activated_at')->nullable();
        });

        Schema::table('child_people', function (Blueprint $table) {
            $table->boolean('is_primary')->default(false);
            $table->boolean('can_view_in_app')->default(true);
            $table->text('custody_notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('child_people', function (Blueprint $table) {
            $table->dropColumn(['is_primary', 'can_view_in_app', 'custody_notes']);
        });

        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn(['app_status', 'app_activated_at']);
        });
    }
};
