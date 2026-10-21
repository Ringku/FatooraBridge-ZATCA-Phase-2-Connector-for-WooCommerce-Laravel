<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compliance_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('status', 20)->default('draft'); // draft | active | retired
            // unverified until every pinned ZATCA item is VERIFIED in the register (doc 10)
            $table->string('verification_status', 20)->default('unverified');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            // Pins xml_mapper, validation_ruleset, security_standard, qr_map, api_profile, sdk_version.
            $table->jsonb('profile');
            $table->text('notes')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->foreignUuid('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE compliance_versions ADD CONSTRAINT compliance_versions_status_check CHECK (status IN ('draft', 'active', 'retired'))");
        DB::statement("ALTER TABLE compliance_versions ADD CONSTRAINT compliance_versions_active_verified_check CHECK (status <> 'active' OR (verification_status = 'verified' AND effective_from IS NOT NULL))");

        Schema::create('validation_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('compliance_version_id')->constrained()->restrictOnDelete();
            $table->string('code', 100);
            $table->string('layer', 20); // business | schema | zatca | security | qr | submission
            $table->string('severity', 10)->default('error'); // error | warning
            $table->boolean('enabled')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->string('handler'); // rule class name
            $table->jsonb('parameters')->nullable();
            $table->text('message_en');
            $table->text('message_ar')->nullable();
            $table->text('solution_en')->nullable();
            $table->text('solution_ar')->nullable();
            $table->string('source', 20)->default('internal'); // internal | zatca_sdk | zatca_api
            $table->timestampsTz();

            $table->unique(['compliance_version_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('validation_rules');
        Schema::dropIfExists('compliance_versions');
    }
};
