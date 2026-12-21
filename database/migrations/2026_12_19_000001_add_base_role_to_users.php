<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B-36 (Dec 2026): the role an account has underneath Director — teacher,
 * chores or kitchen — so that giving someone Director adds to what they
 * already do instead of replacing it. Empty for a Director with nothing
 * underneath (and for every account that is not an admin, whose base is
 * still read from login_type). Nothing is backfilled: existing accounts
 * keep exactly the roles they have.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('base_role', 10)->nullable()->after('login_type');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('base_role');
        });
    }
};
