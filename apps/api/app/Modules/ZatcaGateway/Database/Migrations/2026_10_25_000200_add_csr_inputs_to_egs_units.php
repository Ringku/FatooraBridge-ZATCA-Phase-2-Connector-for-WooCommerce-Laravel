<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CSR inputs of an EGS unit (Detailed Technical Guideline §3.3.3.1) kept with the unit, so a
 * renewal reuses them. The invoice type (functionality map) lives in `capabilities`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('egs_units', function (Blueprint $table) {
            $table->string('common_name')->nullable()->after('name');
            $table->string('location')->nullable()->after('branch_name');
            $table->string('industry')->nullable()->after('location');
        });

        Schema::table('zatca_credentials', function (Blueprint $table) {
            // The compliance credential an onboarding session obtained.
            $table->foreignUuid('onboarding_session_id')->nullable()->after('egs_unit_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('zatca_credentials', function (Blueprint $table) {
            $table->dropConstrainedForeignId('onboarding_session_id');
        });

        Schema::table('egs_units', function (Blueprint $table) {
            $table->dropColumn(['common_name', 'location', 'industry']);
        });
    }
};
