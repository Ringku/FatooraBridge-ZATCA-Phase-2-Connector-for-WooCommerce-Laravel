<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The EGS unit's private signing key, generated with its CSR (Phase 11) and kept in the
 * SecretVault. Only the vault reference is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('egs_units', function (Blueprint $table) {
            $table->uuid('signing_key_ref')->nullable()->after('environment');
        });
    }

    public function down(): void
    {
        Schema::table('egs_units', function (Blueprint $table) {
            $table->dropColumn('signing_key_ref');
        });
    }
};
