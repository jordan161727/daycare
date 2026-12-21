<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a message went to, by name: [{name, rel}, ...] — so the conversation
 * says "To Maria Alam (Mother)" under the text, not only who sent it
 * (24 Nov 2026). Names only, never the numbers. Older messages have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->json('sent_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('sent_to');
        });
    }
};
