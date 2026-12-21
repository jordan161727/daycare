<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "About the child": the family questionnaire from the enrollment packet —
 * behaviour, eating, toileting and child care before Little Angels. Keyed by
 * Child::ABOUT; teachers in the room read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->json('about')->nullable()->after('permissions');
        });
    }

    public function down(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->dropColumn('about');
        });
    }
};
