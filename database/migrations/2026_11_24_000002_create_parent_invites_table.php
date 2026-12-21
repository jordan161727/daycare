<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An invitation texted to a parent to follow one child in the app.
 *
 * Only the SHA-256 of the link's token is kept: the raw token goes out in
 * the text and nowhere else, so this table cannot be read back into working
 * links. A link works for 48 hours. A resend cancels the one before it
 * (cancelled_at) and starts a new row with resend_count one higher; at most
 * three resends a child and parent a day, on the centre's clock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parent_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('child_id')->constrained('children')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            // The number it was sent to, as +1 and ten digits.
            $table->string('phone', 20);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('resend_count')->default(0);
            $table->timestamps();

            $table->index(['child_id', 'person_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parent_invites');
    }
};
