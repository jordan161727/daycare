<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Kitchen page (Dec 2026): today's meals and snacks, the fridge
 * temperature log and a simple food stock list. Allergies come from the
 * children's records, so they have no table here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_meals', function (Blueprint $table) {
            $table->id();
            $table->date('served_on');
            $table->string('slot', 20);
            $table->string('menu', 200)->nullable();
            $table->timestamp('served_at')->nullable();
            $table->foreignId('served_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['served_on', 'slot']);
        });

        Schema::create('fridge_logs', function (Blueprint $table) {
            $table->id();
            $table->string('fridge', 60);
            $table->decimal('temperature', 5, 1);
            $table->timestamp('logged_at');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->timestamps();
            $table->index('logged_at');
        });

        Schema::create('kitchen_stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('quantity', 40)->nullable();
            $table->boolean('running_low')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_stock_items');
        Schema::dropIfExists('fridge_logs');
        Schema::dropIfExists('kitchen_meals');
    }
};
