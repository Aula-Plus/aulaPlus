<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which instruction set version (AiInstructions::version(), 12 hex chars) a
 * call used, so consumption can be compared per prompt. Null for calls that
 * do not use instruction sets (report interpretation, «Ver ejemplo», check).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_records', function (Blueprint $table) {
            $table->string('prompt_version', 16)->nullable()->after('feature');
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_records', function (Blueprint $table) {
            $table->dropColumn('prompt_version');
        });
    }
};
