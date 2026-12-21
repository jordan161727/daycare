<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The centre's calendar entries that are not closures: an event (picture day,
 * a field trip, a parent meeting) or an early close. A closed day stays a
 * closure_days row, because the register and the staff schedule read those.
 * rooms is null for the whole centre, or a list of room names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('calendar_events')) {
            return;
        }

        Schema::create('calendar_events', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12);
            $t->string('title', 120);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('start_time', 5)->nullable();
            $t->string('end_time', 5)->nullable();
            $t->json('rooms')->nullable();
            $t->string('detail', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index('starts_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
    }
};
