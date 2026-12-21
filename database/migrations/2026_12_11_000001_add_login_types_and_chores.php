<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login types (Jordan, 11 Dec 2026): the director picks, on the Teachers
 * form, what a staff account signs in as — Teacher, Kitchen, Chores or
 * Director. Director is an admin account and needs no column; Kitchen and
 * Chores are teacher accounts narrowed to a few pages (see
 * App\Http\Middleware\LimitLoginType), stored in users.login_type. Null is
 * an ordinary teacher, so every existing account reads exactly as before.
 *
 * Chores is a new page: the director lists the day's jobs, whoever is on
 * chores ticks them off, and the tick keeps who and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'login_type')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('login_type', 12)->nullable()->after('role');
            });
        }

        if (! Schema::hasTable('chores')) {
            Schema::create('chores', function (Blueprint $t) {
                $t->id();
                $t->string('name', 120);
                $t->string('area', 60)->nullable();
                $t->unsignedInteger('position')->default(0);
                $t->boolean('active')->default(true);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('chore_checks')) {
            Schema::create('chore_checks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('chore_id')->constrained()->cascadeOnDelete();
                $t->date('done_on');
                $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $t->timestamp('done_at');
                $t->timestamps();
                $t->unique(['chore_id', 'done_on']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chore_checks');
        Schema::dropIfExists('chores');

        if (Schema::hasColumn('users', 'login_type')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('login_type'));
        }
    }
};
