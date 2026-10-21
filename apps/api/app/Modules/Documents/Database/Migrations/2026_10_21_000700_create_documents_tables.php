<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Invoices, credit notes and debit notes share one table so the ICV/PIH chain
        // per EGS unit has a single ordering (Decision D4).
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('egs_unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('document_type', 20);
            $table->string('invoice_kind', 20);
            $table->string('number', 64);
            $table->uuid('zatca_uuid')->unique();
            // Assigned when the document enters the signing chain; locks financial content.
            $table->unsignedBigInteger('icv')->nullable();
            $table->date('issue_date');
            $table->time('issue_time');
            $table->date('supply_date')->nullable();
            $table->char('currency', 3);
            $table->char('tax_currency', 3)->default('SAR');
            $table->decimal('exchange_rate', 20, 10)->nullable();
            $table->decimal('total_line_extension', 20, 2);
            $table->decimal('total_allowances', 20, 2)->default(0);
            $table->decimal('total_charges', 20, 2)->default(0);
            $table->decimal('total_excl_vat', 20, 2);
            $table->decimal('total_vat', 20, 2);
            $table->decimal('total_incl_vat', 20, 2);
            $table->decimal('prepaid_amount', 20, 2)->default(0);
            $table->decimal('payable_amount', 20, 2);
            // Snapshots taken at issue time; later customer/org edits never alter a document.
            $table->jsonb('seller_snapshot');
            $table->jsonb('buyer_snapshot')->nullable();
            $table->jsonb('payment')->nullable();
            $table->string('status', 30);
            $table->string('local_validation_status', 20)->default('pending');
            $table->string('sdk_validation_status', 20)->default('pending');
            $table->string('zatca_status', 30)->default('not_submitted');
            $table->foreignUuid('compliance_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('xml_version', 32)->nullable();
            $table->string('validation_version', 32)->nullable();
            $table->string('source', 20); // api | woocommerce | dashboard | sdk
            $table->string('external_ref')->nullable();
            $table->boolean('auto_submit')->default(true);
            $table->text('qr_tlv_base64')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'document_type', 'number']);
            $table->unique(['egs_unit_id', 'icv']);
            $table->index(['organization_id', 'status', 'created_at']);
            $table->index(['organization_id', 'issue_date']);
        });
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_type_check CHECK (document_type IN ('invoice', 'credit_note', 'debit_note'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_kind_check CHECK (invoice_kind IN ('standard', 'simplified'))");
        DB::statement('CREATE UNIQUE INDEX documents_external_ref_unique ON documents (organization_id, source, external_ref, document_type) WHERE external_ref IS NOT NULL');
        DB::statement("CREATE INDEX documents_in_flight_index ON documents (status, updated_at) WHERE status IN ('QUEUED', 'SIGNED', 'SUBMITTED', 'RETRYING', 'PARTIALLY_PROCESSED')");

        Schema::create('document_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignUuid('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->decimal('quantity', 20, 6);
            $table->string('unit_code', 16)->nullable();
            $table->decimal('unit_price', 20, 6);
            $table->decimal('line_discount', 20, 6)->default(0);
            $table->decimal('line_extension', 20, 2);
            $table->string('vat_category', 8);
            $table->decimal('vat_rate', 7, 4);
            $table->decimal('vat_amount', 20, 2);
            $table->decimal('line_total_incl_vat', 20, 2);
            $table->string('exemption_reason_code', 32)->nullable();
            $table->text('exemption_reason_text')->nullable();
            $table->timestampsTz();

            $table->unique(['document_id', 'line_no']);
        });

        Schema::create('document_allowance_charges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_charge');
            $table->string('reason')->nullable();
            $table->string('reason_code', 16)->nullable();
            $table->decimal('amount', 20, 2);
            $table->decimal('base_amount', 20, 2)->nullable();
            $table->decimal('percentage', 7, 4)->nullable();
            $table->string('vat_category', 8)->nullable();
            $table->decimal('vat_rate', 7, 4)->nullable();
            $table->timestampsTz();

            $table->index('document_id');
        });

        Schema::create('document_references', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('referenced_document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->string('referenced_number', 64);
            $table->date('referenced_issue_date')->nullable();
            $table->string('reason_code', 32)->nullable();
            $table->text('reason')->nullable();
            $table->timestampsTz();

            $table->index('document_id');
            $table->index('referenced_document_id');
        });

        Schema::create('document_artifacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // unsigned_xml | signed_xml | cleared_xml | pdf | qr_png
            $table->string('storage_key'); // object storage key, prefixed org/{organization_id}/
            $table->string('content_type', 100);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->timestampsTz();

            $table->unique(['document_id', 'kind']);
        });

        // Append-only chain record.
        Schema::create('document_hashes', function (Blueprint $table) {
            $table->foreignUuid('document_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('egs_unit_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('icv');
            $table->text('invoice_hash');
            $table->text('previous_invoice_hash');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['egs_unit_id', 'icv']);
        });

        Schema::create('validation_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->string('layer', 20);
            $table->string('status', 20); // passed | failed | skipped
            $table->string('validator_version', 64)->nullable();
            $table->foreignUuid('compliance_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['document_id', 'layer']);
        });

        Schema::create('validation_errors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('validation_result_id')->constrained()->cascadeOnDelete();
            $table->string('code', 100);
            $table->string('field')->nullable();
            $table->string('severity', 10);
            $table->text('message');
            $table->text('solution')->nullable();
            $table->string('source', 20); // internal | zatca_sdk | zatca_api

            $table->index('validation_result_id');
            $table->index(['organization_id', 'code']);
        });

        Schema::create('refund_policies', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->string('mode', 20)->default('off'); // off | manual | auto
            $table->jsonb('rules')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_policies');
        Schema::dropIfExists('validation_errors');
        Schema::dropIfExists('validation_results');
        Schema::dropIfExists('document_hashes');
        Schema::dropIfExists('document_artifacts');
        Schema::dropIfExists('document_references');
        Schema::dropIfExists('document_allowance_charges');
        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
    }
};
