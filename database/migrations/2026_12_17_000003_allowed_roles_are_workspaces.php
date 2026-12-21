<?php

use App\Services\StaffRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * allowed_roles holds workspaces only — chores, kitchen, director (17 Dec
 * 2026). Teacher is the account's base, not a role to pick, so it comes out
 * of the list: a teacher with no other workspace gets [], a Kitchen account
 * keeps ["kitchen"], an admin keeps ["director"]. Nothing about what anyone
 * can open changes. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'allowed_roles')) {
            StaffRoles::backfill();
        }
    }

    public function down(): void
    {
        // The earlier form is read the same way (teacher is the base either
        // way), so there is nothing to put back.
    }
};
