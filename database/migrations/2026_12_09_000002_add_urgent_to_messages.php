<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * An urgent message to a family (9 Dec 2026): it goes to the app as usual
 * and is also texted to every parent with Texts ticked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('messages', 'urgent')) {
            Schema::table('messages', function (Blueprint $t) {
                $t->boolean('urgent')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('messages', 'urgent')) {
            Schema::table('messages', function (Blueprint $t) {
                $t->dropColumn('urgent');
            });
        }
    }
};
