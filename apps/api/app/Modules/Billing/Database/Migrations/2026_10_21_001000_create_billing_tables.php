<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plans and limits are data managed from admin, never code constants.
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('audience', 20)->default('merchant'); // merchant | agency | enterprise
            $table->string('interval', 20); // month | year | usage
            $table->decimal('price_amount', 20, 2)->nullable();
            $table->char('currency', 3)->default('SAR');
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->boolean('is_public')->default(false);
            $table->string('status', 20)->default('draft');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestampsTz();
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            $table->string('feature_key', 100); // e.g. invoices_per_month, api_rpm, credit_notes
            $table->jsonb('value');
            $table->timestampsTz();

            $table->unique(['plan_id', 'feature_key']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('plan_id')->constrained()->restrictOnDelete();
            $table->string('status', 20); // trialing | active | past_due | canceled | expired
            $table->string('gateway', 32)->nullable();
            $table->string('gateway_subscription_id')->nullable();
            $table->timestampTz('trial_ends_at')->nullable();
            $table->timestampTz('current_period_start')->nullable();
            $table->timestampTz('current_period_end')->nullable();
            $table->timestampTz('cancel_at')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'status']);
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('metric', 64);
            $table->unsignedInteger('quantity')->default(1);
            // e.g. "invoice.created:{document_id}" — makes double counting impossible.
            $table->string('dedupe_key')->unique();
            $table->date('period');
            $table->string('source_type', 64)->nullable();
            $table->uuid('source_id')->nullable();
            $table->timestampTz('occurred_at');

            $table->index(['organization_id', 'metric', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('plans');
    }
};
