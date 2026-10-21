<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            // One submission per document: the database refuses duplicates.
            $table->foreignUuid('document_id')->unique()->constrained()->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('status', 30);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_failure_class', 20)->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('finalized_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'next_attempt_at']);
        });
        DB::statement("ALTER TABLE submissions ADD CONSTRAINT submissions_channel_check CHECK (channel IN ('reporting', 'clearance'))");

        // Append-only: one row written per completed HTTP exchange.
        Schema::create('submission_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('submission_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_no');
            $table->string('request_id', 64)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('failure_class', 20)->nullable(); // transient | permanent | credential | unknown
            $table->text('error_message')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();

            $table->unique(['submission_id', 'attempt_no']);
        });

        // Append-only. Raw body lives in object storage.
        Schema::create('zatca_responses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('submission_attempt_id')->unique()->constrained()->restrictOnDelete();
            $table->string('status_value', 64)->nullable();
            $table->jsonb('validation_results')->nullable();
            $table->string('raw_storage_key')->nullable();
            $table->timestampTz('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zatca_responses');
        Schema::dropIfExists('submission_attempts');
        Schema::dropIfExists('submissions');
    }
};
