<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Permissions (Dec 2026, App\Services\Permissions).
 *
 *  - role_permissions: what a role (Teacher, Chores, Kitchen) gets by default,
 *    one row per role once the owner has edited it in Settings › Roles &
 *    permissions. No row means the built-in default, which is today's access.
 *  - user_permissions: one person's changes on top of their role — an extra
 *    permission allowed, or one of the role's removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('role_permissions')) {
            Schema::create('role_permissions', function (Blueprint $table) {
                $table->id();
                $table->string('role', 20)->unique();
                $table->json('permissions');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('user_permissions')) {
            Schema::create('user_permissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('permission', 40);
                $table->string('effect', 10); // allow | remove
                $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['user_id', 'permission']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_permissions');
        Schema::dropIfExists('role_permissions');
    }
};
