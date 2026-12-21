<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where somebody is when they are not in a classroom (Jordan, 22 Dec 2026):
 * kitchen, chores or admin, picked at a room tablet or with Kitchen/Chores
 * at the front door. Only on a check-in with no classroom, so it never
 * counts in a room's ratio. Empty is the plain office / no room, as before.
 * The floor plan counts the open ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_room_checkins', function (Blueprint $table) {
            $table->string('area', 20)->nullable()->after('classroom');
        });
    }

    public function down(): void
    {
        Schema::table('staff_room_checkins', function (Blueprint $table) {
            $table->dropColumn('area');
        });
    }
};
