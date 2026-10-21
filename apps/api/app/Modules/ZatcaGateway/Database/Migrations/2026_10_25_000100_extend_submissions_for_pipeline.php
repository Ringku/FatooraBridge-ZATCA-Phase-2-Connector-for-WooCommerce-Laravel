<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reporting / clearance pipeline (Phase 10, docs/architecture/05 §4).
 *
 * A submission is claimed (`in_flight`) before the HTTP call and released after it, so two
 * workers never send the same document at once and a crashed worker is visible as a stale
 * claim. Because workers run under row-level security, the scheduler finds due work across
 * organizations through one narrow definer function that returns ids only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->foreignUuid('egs_unit_id')->nullable()->after('document_id')->constrained()->restrictOnDelete();
            $table->string('last_outcome', 30)->nullable()->after('last_failure_class');
            $table->timestampTz('claimed_at')->nullable()->after('next_attempt_at');
            // attempt_count at the start of the current retry round (manual retry starts a new one).
            $table->unsignedSmallInteger('round_started_at_attempt')->default(0)->after('attempt_count');
        });
        DB::statement("ALTER TABLE submissions ADD CONSTRAINT submissions_status_check CHECK (status IN ('pending', 'in_flight', 'retry_scheduled', 'paused', 'succeeded', 'rejected', 'failed'))");

        Schema::table('submission_attempts', function (Blueprint $table) {
            $table->string('endpoint', 30)->nullable()->after('attempt_no');
            $table->string('outcome', 30)->nullable()->after('http_status');
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fb_due_submissions(p_now timestamptz, p_stale_before timestamptz, p_limit integer)
                RETURNS TABLE (organization_id uuid, document_id uuid)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public
                AS $$
                    (SELECT s.organization_id, s.document_id
                       FROM submissions s
                      WHERE (s.status = 'retry_scheduled' AND s.next_attempt_at <= p_now)
                         OR (s.status = 'in_flight' AND s.claimed_at < p_stale_before)
                         OR (s.status = 'pending' AND s.created_at < p_stale_before)
                      ORDER BY s.next_attempt_at NULLS FIRST
                      LIMIT p_limit)
                    UNION ALL
                    -- Signed documents whose submit job was lost.
                    (SELECT d.organization_id, d.id
                       FROM documents d
                      WHERE d.status = 'SIGNED' AND d.auto_submit AND d.updated_at < p_stale_before
                        AND NOT EXISTS (SELECT 1 FROM submissions s WHERE s.document_id = d.id)
                      LIMIT p_limit)
                $$;

            REVOKE ALL ON FUNCTION fb_due_submissions(timestamptz, timestamptz, integer) FROM PUBLIC;
        SQL);

        $role = (string) config('database.app_role');
        if (DB::selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$role])) {
            DB::unprepared('GRANT EXECUTE ON FUNCTION fb_due_submissions(timestamptz, timestamptz, integer) TO "'.str_replace('"', '""', $role).'"');
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fb_due_submissions(timestamptz, timestamptz, integer)');

        Schema::table('submission_attempts', function (Blueprint $table) {
            $table->dropColumn(['endpoint', 'outcome']);
        });

        DB::statement('ALTER TABLE submissions DROP CONSTRAINT IF EXISTS submissions_status_check');
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('egs_unit_id');
            $table->dropColumn(['last_outcome', 'claimed_at', 'round_started_at_attempt']);
        });
    }
};
