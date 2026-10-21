<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connected_stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('platform', 20); // woocommerce | laravel | custom
            $table->string('name');
            $table->string('url')->nullable();
            $table->string('status', 20)->default('active');
            $table->jsonb('settings')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();

            $table->index('organization_id');
        });

        Schema::create('api_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('connected_store_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('prefix', 16); // fb_live_ | fb_test_
            $table->char('key_hash', 64)->unique(); // sha256; plaintext is shown once and never stored
            $table->char('last_four', 4);
            $table->jsonb('scopes');
            $table->string('environment', 20);
            $table->jsonb('ip_allowlist')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index('organization_id');
        });
        DB::statement("ALTER TABLE api_keys ADD CONSTRAINT api_keys_env_check CHECK (environment IN ('test', 'live'))");

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->constrained()->nullOnDelete();
            $table->string('key', 255);
            $table->string('endpoint', 255);
            $table->char('request_hash', 64);
            $table->string('state', 20)->default('processing'); // processing | completed
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->unique(['organization_id', 'endpoint', 'key']);
            $table->index('expires_at');
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('url', 2048);
            $table->string('description')->nullable();
            $table->jsonb('events');
            $table->string('status', 20)->default('active');
            // HMAC secrets must be recoverable to sign, so they live in SecretVault.
            $table->string('secret_vault_ref');
            $table->string('previous_secret_vault_ref')->nullable();
            $table->timestampTz('secret_rotated_at')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestampTz('disabled_at')->nullable();
            $table->timestampsTz();

            $table->index('organization_id');
        });

        // Transactional outbox: written in the same transaction as the state change.
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary(); // exposed as event_id
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('type', 64);
            $table->string('api_version', 16);
            $table->jsonb('payload');
            $table->timestampTz('occurred_at');
            $table->timestampTz('dispatched_at')->nullable();

            $table->index(['organization_id', 'occurred_at']);
        });
        DB::statement('CREATE INDEX webhook_events_undispatched_index ON webhook_events (occurred_at) WHERE dispatched_at IS NULL');

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('webhook_event_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('webhook_endpoint_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->string('status', 20)->default('pending'); // pending | delivered | retrying | failed
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();

            $table->unique(['webhook_event_id', 'webhook_endpoint_id']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('connected_stores');
    }
};
