<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Endpoints/headers live here, not in code (register items Z-API-*).
        Schema::create('zatca_api_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->string('environment', 20);
            $table->string('base_url')->nullable();
            $table->jsonb('endpoints')->nullable();
            $table->jsonb('headers')->nullable();
            $table->string('verification_status', 20)->default('unverified');
            $table->string('status', 20)->default('draft');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE zatca_api_profiles ADD CONSTRAINT zatca_api_profiles_env_check CHECK (environment IN ('sandbox', 'simulation', 'production'))");

        Schema::create('egs_units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('zatca_api_profile_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('serial_number')->nullable();
            $table->string('environment', 20);
            // Declared invoice-type capabilities (format: register item Z-CSR-03).
            $table->jsonb('capabilities')->nullable();
            $table->string('branch_name')->nullable();
            // Chain state: advanced only inside the signing transaction (doc 05 §2).
            $table->unsignedBigInteger('last_icv')->default(0);
            $table->text('last_invoice_hash')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestampTz('activated_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'name']);
        });
        DB::statement("ALTER TABLE egs_units ADD CONSTRAINT egs_units_env_check CHECK (environment IN ('sandbox', 'simulation', 'production'))");

        Schema::create('zatca_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('egs_unit_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // compliance | production
            // Pointer into SecretVault; the secret itself is never stored in this table.
            $table->string('vault_ref');
            $table->string('request_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['egs_unit_id', 'kind', 'status']);
            $table->index('expires_at');
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('zatca_credential_id')->unique()->constrained()->restrictOnDelete();
            $table->text('certificate_pem'); // public certificate only
            $table->string('serial');
            $table->text('issuer');
            $table->text('subject');
            $table->string('fingerprint_sha256', 64);
            $table->timestampTz('not_before');
            $table->timestampTz('not_after');
            $table->timestampsTz();

            $table->index('not_after');
        });

        Schema::create('onboarding_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('egs_unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('current_step')->default(1);
            $table->string('status', 20)->default('in_progress');
            // Wizard progress only — never OTPs, CSR private material or secrets.
            $table->jsonb('state')->nullable();
            $table->foreignUuid('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('compliance_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('onboarding_session_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 20);
            $table->string('invoice_kind', 20);
            $table->string('status', 20);
            $table->jsonb('response')->nullable();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampsTz();

            $table->index('onboarding_session_id');
        });

        Schema::create('zatca_error_catalog', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('source', 20); // zatca_api | zatca_sdk | internal
            $table->string('code', 100);
            // false = shown to merchants as "FatooraBridge interpretation" (doc 05 §8)
            $table->boolean('verified')->default(false);
            $table->string('title_en');
            $table->string('title_ar')->nullable();
            $table->text('cause_en')->nullable();
            $table->text('cause_ar')->nullable();
            $table->text('fix_en')->nullable();
            $table->text('fix_ar')->nullable();
            $table->string('doc_reference')->nullable();
            $table->timestampsTz();

            $table->unique(['source', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zatca_error_catalog');
        Schema::dropIfExists('compliance_checks');
        Schema::dropIfExists('onboarding_sessions');
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('zatca_credentials');
        Schema::dropIfExists('egs_units');
        Schema::dropIfExists('zatca_api_profiles');
    }
};
