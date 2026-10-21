<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Region / province of the buyer address (cbc:CountrySubentity), required by the buyer
 * address rule BR-KSA-10 as implemented in the ZATCA SDK 3.0.8 schematron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('country_subentity', 127)->nullable()->after('postal_code');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('country_subentity');
        });
    }
};
