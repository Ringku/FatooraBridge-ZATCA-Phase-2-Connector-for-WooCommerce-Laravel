<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps why a layer was skipped/unavailable and where each rule comes from, so stored
 * results explain themselves without the code that produced them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validation_results', function (Blueprint $table) {
            $table->text('note')->nullable()->after('duration_ms');
        });

        Schema::table('validation_errors', function (Blueprint $table) {
            $table->string('reference')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('validation_errors', function (Blueprint $table) {
            $table->dropColumn('reference');
        });

        Schema::table('validation_results', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
