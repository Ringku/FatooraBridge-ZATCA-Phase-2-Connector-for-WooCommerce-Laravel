<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level defences (docs/architecture/07-security-architecture.md §3, 03-database-erd.md §6):
 * row-level security on tenant tables, least-privilege grants for the runtime role,
 * append-only compliance tables, and immutability of documents once they enter the signing chain.
 *
 * Keep this migration last: later migrations that add tenant tables must enable RLS themselves.
 */
return new class extends Migration
{
    /** Tenant tables whose rows are visible only when app.org_id matches. */
    private const TENANT_TABLES = [
        'tax_rates', 'customers', 'products',
        'egs_units', 'zatca_credentials', 'certificates', 'onboarding_sessions', 'compliance_checks',
        'documents', 'document_lines', 'document_allowance_charges', 'document_references',
        'document_artifacts', 'document_hashes', 'validation_results', 'validation_errors', 'refund_policies',
        'submissions', 'submission_attempts', 'zatca_responses',
        'connected_stores', 'api_keys', 'idempotency_keys',
        'webhook_endpoints', 'webhook_events', 'webhook_deliveries',
        'subscriptions', 'usage_records', 'support_tickets', 'health_reports',
    ];

    /** The runtime role may insert and read these, never change or remove them. */
    private const APPEND_ONLY_TABLES = [
        'audit_logs', 'document_hashes', 'submission_attempts', 'zatca_responses',
    ];

    /** Document children frozen together with their parent document. */
    private const DOCUMENT_CHILD_TABLES = [
        'document_lines', 'document_allowance_charges', 'document_references',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fb_current_org() RETURNS uuid
                LANGUAGE sql STABLE
                AS $$ SELECT NULLIF(current_setting('app.org_id', true), '')::uuid $$;
        SQL);

        foreach (self::TENANT_TABLES as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (organization_id = fb_current_org())
                    WITH CHECK (organization_id = fb_current_org());
            SQL);
        }

        // Platform-level audit rows (organization_id NULL) are writable but only readable by the owner.
        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY;
            CREATE POLICY tenant_read ON audit_logs FOR SELECT
                USING (organization_id = fb_current_org());
            CREATE POLICY tenant_insert ON audit_logs FOR INSERT
                WITH CHECK (organization_id IS NULL OR organization_id = fb_current_org());
        SQL);

        $this->createImmutabilityTriggers();
        $this->createApiKeyResolver();
        $this->grantRuntimeRole();
    }

    public function down(): void
    {
        $role = $this->runtimeRole();
        if ($role !== null) {
            DB::unprepared("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE SELECT, INSERT, UPDATE, DELETE ON TABLES FROM {$role}");
            DB::unprepared("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE USAGE, SELECT ON SEQUENCES FROM {$role}");
            DB::unprepared("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$role}");
            DB::unprepared("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$role}");
        }

        DB::unprepared('DROP FUNCTION IF EXISTS fb_resolve_api_key(text)');

        DB::unprepared('DROP TRIGGER IF EXISTS egs_units_chain_guard ON egs_units');
        DB::unprepared('DROP FUNCTION IF EXISTS fb_egs_chain_guard()');
        foreach (self::DOCUMENT_CHILD_TABLES as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_immutability_guard ON {$table}");
        }
        DB::unprepared('DROP FUNCTION IF EXISTS fb_document_child_guard()');
        DB::unprepared('DROP TRIGGER IF EXISTS documents_immutability_guard ON documents');
        DB::unprepared('DROP FUNCTION IF EXISTS fb_document_guard()');

        DB::unprepared('DROP POLICY IF EXISTS tenant_read ON audit_logs');
        DB::unprepared('DROP POLICY IF EXISTS tenant_insert ON audit_logs');
        DB::unprepared('ALTER TABLE audit_logs DISABLE ROW LEVEL SECURITY');
        foreach (self::TENANT_TABLES as $table) {
            DB::unprepared("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::unprepared("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }

        DB::unprepared('DROP FUNCTION IF EXISTS fb_current_org()');
    }

    private function createImmutabilityTriggers(): void
    {
        // A document is locked once it holds an ICV: it is part of the hash chain and
        // corrections must go through credit/debit notes. Status columns stay writable.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fb_document_guard() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.icv IS NOT NULL THEN
                        RAISE EXCEPTION 'document % is in the signing chain and cannot be deleted', OLD.id
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.icv IS NOT NULL AND (
                    NEW.organization_id, NEW.egs_unit_id, NEW.customer_id, NEW.document_type, NEW.invoice_kind,
                    NEW.number, NEW.zatca_uuid, NEW.icv, NEW.issue_date, NEW.issue_time, NEW.supply_date,
                    NEW.currency, NEW.tax_currency, NEW.exchange_rate,
                    NEW.total_line_extension, NEW.total_allowances, NEW.total_charges, NEW.total_excl_vat,
                    NEW.total_vat, NEW.total_incl_vat, NEW.prepaid_amount, NEW.payable_amount,
                    NEW.seller_snapshot, NEW.buyer_snapshot, NEW.payment, NEW.qr_tlv_base64,
                    NEW.compliance_version_id, NEW.xml_version, NEW.validation_version
                ) IS DISTINCT FROM (
                    OLD.organization_id, OLD.egs_unit_id, OLD.customer_id, OLD.document_type, OLD.invoice_kind,
                    OLD.number, OLD.zatca_uuid, OLD.icv, OLD.issue_date, OLD.issue_time, OLD.supply_date,
                    OLD.currency, OLD.tax_currency, OLD.exchange_rate,
                    OLD.total_line_extension, OLD.total_allowances, OLD.total_charges, OLD.total_excl_vat,
                    OLD.total_vat, OLD.total_incl_vat, OLD.prepaid_amount, OLD.payable_amount,
                    OLD.seller_snapshot, OLD.buyer_snapshot, OLD.payment, OLD.qr_tlv_base64,
                    OLD.compliance_version_id, OLD.xml_version, OLD.validation_version
                ) THEN
                    RAISE EXCEPTION 'document % is in the signing chain; only status fields may change', OLD.id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END $$;

            CREATE TRIGGER documents_immutability_guard
                BEFORE UPDATE OR DELETE ON documents
                FOR EACH ROW EXECUTE FUNCTION fb_document_guard();

            -- SECURITY DEFINER so the parent lookup is not affected by the caller's RLS context.
            CREATE OR REPLACE FUNCTION fb_document_child_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public
                AS $$
            DECLARE
                doc_ids uuid[];
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    doc_ids := ARRAY[NEW.document_id];
                ELSIF TG_OP = 'DELETE' THEN
                    doc_ids := ARRAY[OLD.document_id];
                ELSE
                    doc_ids := ARRAY[OLD.document_id, NEW.document_id];
                END IF;

                IF EXISTS (SELECT 1 FROM documents WHERE id = ANY (doc_ids) AND icv IS NOT NULL) THEN
                    RAISE EXCEPTION '% rows of a document in the signing chain cannot change', TG_TABLE_NAME
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END $$;

            -- The chain counter only moves forward.
            CREATE OR REPLACE FUNCTION fb_egs_chain_guard() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
            BEGIN
                IF NEW.last_icv < OLD.last_icv THEN
                    RAISE EXCEPTION 'egs unit % chain cannot move backwards (% -> %)', OLD.id, OLD.last_icv, NEW.last_icv
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER egs_units_chain_guard
                BEFORE UPDATE OF last_icv ON egs_units
                FOR EACH ROW EXECUTE FUNCTION fb_egs_chain_guard();
        SQL);

        foreach (self::DOCUMENT_CHILD_TABLES as $table) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$table}_immutability_guard
                    BEFORE INSERT OR UPDATE OR DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION fb_document_child_guard();
            SQL);
        }
    }

    /**
     * API-key authentication happens before the tenant is known, so RLS would hide the key.
     * This narrow definer function is the only cross-tenant read the runtime role gets.
     */
    private function createApiKeyResolver(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fb_resolve_api_key(p_key_hash text)
                RETURNS TABLE (
                    id uuid, organization_id uuid, connected_store_id uuid, scopes jsonb,
                    environment varchar, ip_allowlist jsonb, expires_at timestamptz, revoked_at timestamptz
                )
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public
                AS $$
                    SELECT k.id, k.organization_id, k.connected_store_id, k.scopes,
                           k.environment, k.ip_allowlist, k.expires_at, k.revoked_at
                    FROM api_keys k
                    WHERE k.key_hash = p_key_hash
                $$;

            REVOKE ALL ON FUNCTION fb_resolve_api_key(text) FROM PUBLIC;
        SQL);
    }

    private function grantRuntimeRole(): void
    {
        $role = $this->runtimeRole();
        if ($role === null) {
            return;
        }

        DB::unprepared(<<<SQL
            GRANT USAGE ON SCHEMA public TO {$role};
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role};
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role};
            REVOKE ALL ON migrations FROM {$role};
            GRANT EXECUTE ON FUNCTION fb_resolve_api_key(text) TO {$role};
            ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$role};
            ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$role};
        SQL);

        foreach (self::APPEND_ONLY_TABLES as $table) {
            DB::unprepared("REVOKE UPDATE, DELETE, TRUNCATE ON {$table} FROM {$role}");
        }
    }

    /** Returns the quoted runtime role name, or null when the role does not exist (e.g. a bare CI database). */
    private function runtimeRole(): ?string
    {
        $role = (string) config('database.app_role');
        $exists = DB::selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$role]);

        return $exists ? '"'.str_replace('"', '""', $role).'"' : null;
    }
};
