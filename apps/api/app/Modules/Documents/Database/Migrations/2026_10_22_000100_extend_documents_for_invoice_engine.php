<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 adjustments:
 * - the EGS unit is chosen when a document enters the signing chain, not at creation;
 * - every document records whether it came from a test or live credential, so test
 *   documents can never be routed to production;
 * - the VAT breakdown computed at creation is stored and frozen with the document;
 * - document_events gives each document an append-only technical timeline.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE documents ALTER COLUMN egs_unit_id DROP NOT NULL');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_chain_requires_egs_check CHECK (icv IS NULL OR egs_unit_id IS NOT NULL)');

        Schema::table('documents', function (Blueprint $table) {
            $table->string('environment', 10)->default('test')->after('source');
            $table->jsonb('tax_breakdown')->default('[]')->after('payable_amount');
            $table->index(['organization_id', 'document_type', 'created_at']);
        });
        DB::statement('ALTER TABLE documents ALTER COLUMN environment DROP DEFAULT');
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_environment_check CHECK (environment IN ('test', 'live'))");

        // Stored, not recomputed, so a later change of calculation policy cannot alter history.
        Schema::table('document_allowance_charges', function (Blueprint $table) {
            $table->decimal('vat_amount', 20, 2)->default(0)->after('vat_rate');
        });

        Schema::table('tax_categories', function (Blueprint $table) {
            $table->string('rate_rule', 10)->default('zero'); // positive | zero
            $table->string('source', 64)->nullable();
        });

        Schema::create('document_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained()->restrictOnDelete();
            $table->string('type', 64); // created | status_changed | ...
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->jsonb('data')->nullable();
            $table->string('actor_type', 20);
            $table->uuid('actor_id')->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestampTz('occurred_at')->useCurrent();

            $table->index(['document_id', 'occurred_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE document_events ENABLE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON document_events
                USING (organization_id = fb_current_org())
                WITH CHECK (organization_id = fb_current_org());
        SQL);
        $role = $this->runtimeRole();
        if ($role !== null) {
            DB::unprepared("REVOKE UPDATE, DELETE, TRUNCATE ON document_events FROM {$role}");
        }

        $this->replaceDocumentGuard(withPhase4Columns: true);
    }

    public function down(): void
    {
        $this->replaceDocumentGuard(withPhase4Columns: false);

        Schema::dropIfExists('document_events');

        Schema::table('tax_categories', function (Blueprint $table) {
            $table->dropColumn(['rate_rule', 'source']);
        });

        Schema::table('document_allowance_charges', function (Blueprint $table) {
            $table->dropColumn('vat_amount');
        });

        DB::statement('ALTER TABLE documents DROP CONSTRAINT documents_environment_check');
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'document_type', 'created_at']);
            $table->dropColumn(['environment', 'tax_breakdown']);
        });

        DB::statement('ALTER TABLE documents DROP CONSTRAINT documents_chain_requires_egs_check');
        DB::statement('ALTER TABLE documents ALTER COLUMN egs_unit_id SET NOT NULL');
    }

    /** Re-creates fb_document_guard() so the new columns are frozen once a document holds an ICV. */
    private function replaceDocumentGuard(bool $withPhase4Columns): void
    {
        $columns = [
            'organization_id', 'egs_unit_id', 'customer_id', 'document_type', 'invoice_kind',
            'number', 'zatca_uuid', 'icv', 'issue_date', 'issue_time', 'supply_date',
            'currency', 'tax_currency', 'exchange_rate',
            'total_line_extension', 'total_allowances', 'total_charges', 'total_excl_vat',
            'total_vat', 'total_incl_vat', 'prepaid_amount', 'payable_amount',
            'seller_snapshot', 'buyer_snapshot', 'payment', 'qr_tlv_base64',
            'compliance_version_id', 'xml_version', 'validation_version',
        ];
        if ($withPhase4Columns) {
            array_push($columns, 'environment', 'tax_breakdown');
        }

        $new = implode(', ', array_map(fn ($c) => "NEW.{$c}", $columns));
        $old = implode(', ', array_map(fn ($c) => "OLD.{$c}", $columns));

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION fb_document_guard() RETURNS trigger
                LANGUAGE plpgsql
                AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.icv IS NOT NULL THEN
                        RAISE EXCEPTION 'document % is in the signing chain and cannot be deleted', OLD.id
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.icv IS NOT NULL AND ({$new}) IS DISTINCT FROM ({$old}) THEN
                    RAISE EXCEPTION 'document % is in the signing chain; only status fields may change', OLD.id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END \$\$;
        SQL);
    }

    private function runtimeRole(): ?string
    {
        $role = (string) config('database.app_role');
        $exists = DB::selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$role]);

        return $exists ? '"'.str_replace('"', '""', $role).'"' : null;
    }
};
