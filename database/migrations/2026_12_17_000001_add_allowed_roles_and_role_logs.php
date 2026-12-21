<?php

use App\Services\StaffRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Role selection at sign-in (Dec 2026): the workspaces each member of staff
 * may pick, and a log of which one they worked in when.
 *
 * Every account is given its current login type as its one role: Kitchen →
 * kitchen, Chores → chores, an admin → director, everyone else → teacher
 * (Jordan, 17 Dec 2026: teachers keep the teacher app). users.login_type
 * stays: it is still the account's main role and what makes it an admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'allowed_roles')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('allowed_roles')->nullable()->after('login_type');
            });
        }

        if (! Schema::hasTable('role_logs')) {
            Schema::create('role_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('staff_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 20);
                $table->timestamp('started_at');
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();
                $table->index(['staff_id', 'ended_at']);
            });
        }

        StaffRoles::backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_logs');
        if (Schema::hasColumn('users', 'allowed_roles')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('allowed_roles');
            });
        }
    }
};
