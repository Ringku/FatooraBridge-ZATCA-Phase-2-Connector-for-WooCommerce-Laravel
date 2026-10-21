<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seller national address (XML Std v1.2 BR-KSA-09), snapshotted onto every document.
 * Filled by the onboarding wizard (Phase 11).
 */
return new class extends Migration
{
    private const COLUMNS = ['street', 'building_number', 'additional_number', 'district', 'city', 'postal_code', 'country_code', 'country_subentity'];

    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('street')->nullable();
            $table->string('building_number', 16)->nullable();
            $table->string('additional_number', 16)->nullable();
            $table->string('district')->nullable();
            $table->string('city')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('country_subentity', 127)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
