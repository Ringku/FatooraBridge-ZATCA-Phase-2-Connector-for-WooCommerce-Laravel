<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject');
            $table->text('body');
            $table->string('status', 20)->default('open');
            $table->string('priority', 10)->default('normal');
            // Related ids for the timeline: document, request_id, submission, error code.
            $table->jsonb('related')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'status']);
            $table->index(['status', 'priority']);
        });

        // Technical health report — explicitly not a legal certification.
        Schema::create('health_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('overall', 10); // green | yellow | red
            $table->jsonb('checks');
            $table->timestampTz('generated_at');

            $table->index(['organization_id', 'generated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_reports');
        Schema::dropIfExists('support_tickets');
    }
};
