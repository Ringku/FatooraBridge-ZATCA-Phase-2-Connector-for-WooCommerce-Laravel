<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Envelope-encrypted secrets (private keys, CSID secrets, webhook secrets). Only ciphertext
 * and wrapped data keys are stored; the master key lives outside the database
 * (docs/architecture/07-security-architecture.md §4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_secrets', function (Blueprint $table) {
            $table->uuid('id')->primary(); // the vault reference handed to business code
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('environment', 20);
            $table->string('purpose', 64);
            $table->unsignedSmallInteger('key_version');
            $table->text('wrapped_key');
            $table->text('ciphertext')->nullable(); // null once destroyed
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('destroyed_at')->nullable();

            $table->index('organization_id');
        });
        DB::statement("ALTER TABLE vault_secrets ADD CONSTRAINT vault_secrets_env_check CHECK (environment IN ('sandbox', 'simulation', 'production'))");

        DB::unprepared(<<<'SQL'
            ALTER TABLE vault_secrets ENABLE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON vault_secrets
                USING (organization_id = fb_current_org())
                WITH CHECK (organization_id = fb_current_org());
        SQL);

        $role = (string) config('database.app_role');
        if (DB::selectOne('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [$role])) {
            DB::unprepared('REVOKE DELETE, TRUNCATE ON vault_secrets FROM "'.str_replace('"', '""', $role).'"');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vault_secrets');
    }
};
