<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A call, a text or a note about a child's parent, written by the staff
 * member who made it — the child card's Contact history.
 *
 * The staff member's name and role are frozen on the row, as the activity
 * log does with actor_name: "by Patrick, Teacher" must still read so after
 * his account is renamed or removed. A parent removed from the child keeps
 * their history; the line then names them from parent_name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parent_contact_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('child_id')->constrained('children')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->string('parent_name', 160)->nullable();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('staff_name', 120);
            $table->string('staff_role', 40)->nullable();
            // call / sms / note
            $table->string('type', 10);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['child_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parent_contact_logs');
    }
};
