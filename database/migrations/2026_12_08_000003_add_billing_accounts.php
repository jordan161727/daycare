<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing & subsidy, December 2026 redesign.
 *
 * A family billing account (a six-digit number, from 200001) that brothers and
 * sisters share, and on each child: who pays (DSS, private, or DSS with a
 * parent share), the parent share, the full weekly tuition, the security
 * deposit and any credit days. No charges or balances yet: there is no ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 12)->unique();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::table('children', function (Blueprint $table) {
            $table->foreignId('billing_account_id')->nullable()->after('responsible_for_payment')->constrained('billing_accounts')->nullOnDelete();
            $table->string('pay_type', 20)->nullable()->after('billing_account_id');
            $table->decimal('parent_share', 8, 2)->nullable()->after('pay_type');
            $table->decimal('weekly_tuition', 8, 2)->nullable()->after('parent_share');
            $table->decimal('security_deposit', 8, 2)->nullable()->after('weekly_tuition');
            $table->string('credit_days', 60)->nullable()->after('security_deposit');
        });
    }

    public function down(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billing_account_id');
            $table->dropColumn(['pay_type', 'parent_share', 'weekly_tuition', 'security_deposit', 'credit_days']);
        });
        Schema::dropIfExists('billing_accounts');
    }
};
