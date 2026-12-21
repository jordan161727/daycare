<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One parent a child uses the AngelNest app (24 Nov 2026): the "App parent",
 * picked on the child's Family. Only that parent can sign in and see this
 * child in the app; Texts are unchanged — both parents still get Messages.
 *
 * Nothing is set on deploy. A child with one parent who could use the app
 * (Texts ticked, no restriction) treats them as the App parent without a
 * pick; a child with two or more waits for the office to choose
 * (App\Services\AppParent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('child_people', function (Blueprint $table) {
            $table->boolean('is_app_parent')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('child_people', function (Blueprint $table) {
            $table->dropColumn('is_app_parent');
        });
    }
};
