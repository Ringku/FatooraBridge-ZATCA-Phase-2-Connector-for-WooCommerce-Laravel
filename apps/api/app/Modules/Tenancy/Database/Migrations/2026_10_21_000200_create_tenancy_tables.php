<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 20);
            $table->string('legal_name');
            $table->string('legal_name_ar')->nullable();
            $table->string('vat_number', 32)->nullable();
            $table->string('commercial_registration', 64)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('default_locale', 5)->default('ar');
            $table->string('data_region', 32)->nullable();
            $table->timestampsTz();
            // Soft delete only: compliance records must outlive the account (doc 03 §7).
            $table->softDeletesTz();

            $table->index(['type', 'status']);
        });
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_type_check CHECK (type IN ('platform', 'agency', 'merchant'))");

        Schema::create('organization_user', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampsTz();

            $table->primary(['organization_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('agency_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_org_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUuid('merchant_org_id')->constrained('organizations')->restrictOnDelete();
            $table->string('access_level', 20)->default('manage'); // view | support | manage
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->index('merchant_org_id');
        });
        DB::statement('ALTER TABLE agency_clients ADD CONSTRAINT agency_clients_distinct_check CHECK (agency_org_id <> merchant_org_id)');
        DB::statement('CREATE UNIQUE INDEX agency_clients_active_unique ON agency_clients (agency_org_id, merchant_org_id) WHERE ended_at IS NULL');

        Schema::create('invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('email');
            $table->string('role', 50);
            $table->string('token_hash', 64)->unique();
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'email']);
        });

        Schema::create('branding_profiles', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->string('brand_name')->nullable();
            $table->string('logo_key')->nullable();
            $table->string('favicon_key')->nullable();
            $table->jsonb('colors')->nullable();
            $table->string('support_email')->nullable();
            $table->string('support_phone', 32)->nullable();
            $table->string('custom_domain')->nullable()->unique();
            $table->timestampTz('domain_verified_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branding_profiles');
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('agency_clients');
        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organizations');
    }
};
