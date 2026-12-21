<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The family billing account's ledger: a charge each week for what the family
 * owes (posted on Mondays by billing:post-weekly-charges) and the payments the
 * office records. Balance = charges − payments. Amounts are always positive;
 * the kind says which way they go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->cascadeOnDelete();
            $table->string('kind', 10); // charge | payment
            $table->decimal('amount', 10, 2);
            $table->date('posted_on');
            // The Monday a weekly charge is for: one charge per account per week.
            $table->date('week_of')->nullable();
            $table->string('method', 30)->nullable();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['billing_account_id', 'kind', 'week_of']);
            $table->index(['billing_account_id', 'posted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_entries');
    }
};
