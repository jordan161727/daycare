<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The permissions a parent signs on the enrollment packet (emergency
 * treatment, photos, walks, treats, sunscreen…), one answer each: allowed,
 * not allowed, or not asked yet — with the date signed and an optional
 * detail such as the sunscreen brand. Keyed by Child::PERMISSIONS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('health');
        });
    }

    public function down(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
