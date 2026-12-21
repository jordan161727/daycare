<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fridge readings are a food-safety record (QA, 17 Dec 2026): one can be
 * corrected or removed, never lost. A removed reading is hidden from the
 * Kitchen page but kept; every change is a row in fridge_log_changes —
 * who, when, the old value, the new one and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fridge_logs', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('note');
            $table->foreignId('removed_by')->nullable()->after('removed_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('fridge_log_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fridge_log_id')->constrained('fridge_logs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20); // corrected, removed
            $table->string('old_fridge', 60);
            $table->decimal('old_temperature', 5, 1);
            $table->string('old_note', 200)->nullable();
            $table->string('new_fridge', 60)->nullable();
            $table->decimal('new_temperature', 5, 1)->nullable();
            $table->string('new_note', 200)->nullable();
            $table->string('reason', 200);
            $table->timestamps();
            $table->index(['fridge_log_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fridge_log_changes');
        Schema::table('fridge_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn('removed_at');
        });
    }
};
