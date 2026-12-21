<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A booked day somebody changed by hand on the register (QA, Dec 2026).
 *
 * A child's booked days come from the days on their record; a tick or untick
 * made on the register for one particular day wins over that, for that day
 * only. Without a mark the two could not be told apart, so every new week
 * copied the last one forward — hand changes and all — and a record saying
 * Mon/Wed/Fri was never read again once a child had a week behind them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schedule_slots', 'overridden')) {
            return;
        }

        Schema::table('schedule_slots', function (Blueprint $table) {
            $table->boolean('overridden')->default(false)->after('is_scheduled');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('schedule_slots', 'overridden')) {
            Schema::table('schedule_slots', function (Blueprint $table) {
                $table->dropColumn('overridden');
            });
        }
    }
};
