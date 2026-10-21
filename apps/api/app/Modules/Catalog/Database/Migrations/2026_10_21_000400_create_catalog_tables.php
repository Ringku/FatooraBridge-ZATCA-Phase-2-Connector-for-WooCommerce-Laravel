<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Platform-wide reference data. Codes are loaded from verified ZATCA sources
        // only (register item Z-XML-03), never seeded from assumptions.
        Schema::create('tax_categories', function (Blueprint $table) {
            $table->string('code', 8)->primary();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->boolean('requires_exemption_reason')->default(false);
            $table->timestampsTz();
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('tax_category_code', 8);
            $table->foreign('tax_category_code')->references('code')->on('tax_categories')->restrictOnDelete();
            $table->decimal('rate', 7, 4);
            $table->string('exemption_reason_code', 32)->nullable();
            $table->text('exemption_reason_text')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();

            $table->index('organization_id');
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('type', 10)->default('b2c'); // b2b | b2c
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('vat_number', 32)->nullable();
            $table->string('other_id', 64)->nullable();
            $table->string('other_id_scheme', 16)->nullable();
            $table->string('street')->nullable();
            $table->string('building_number', 16)->nullable();
            $table->string('additional_number', 16)->nullable();
            $table->string('district')->nullable();
            $table->string('city')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('external_ref')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['organization_id', 'name']);
            $table->index(['organization_id', 'vat_number']);
            $table->unique(['organization_id', 'external_ref']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('sku', 100)->nullable();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->decimal('unit_price', 20, 6)->nullable();
            $table->string('unit_code', 16)->nullable();
            $table->foreignUuid('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_ref')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'sku']);
            $table->unique(['organization_id', 'external_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('tax_categories');
    }
};
