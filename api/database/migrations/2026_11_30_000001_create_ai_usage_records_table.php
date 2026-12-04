<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per AI call made for a record (an AI proposal, a report): which
 * provider and model answered, how it ended, token counts, estimated cost and
 * latency. Counts and ids only: no prompt, context, response or key is ever
 * stored here (CLAUDE.md rules 2 and 11).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 64);
            $table->nullableMorphs('subject');
            $table->string('provider', 32);
            $table->string('model', 191)->nullable();
            $table->string('outcome', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('stop_reason', 32)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_creation_input_tokens')->default(0);
            $table->unsignedInteger('cache_read_input_tokens')->default(0);
            $table->decimal('estimated_cost_usd', 12, 6)->nullable();
            $table->unsignedInteger('latency_ms');
            $table->timestamps();

            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_records');
    }
};
