<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Seguir» (screen 21, PA-124, ClickUp 1dfd3mc56kp entrega 2): a person adds
 * a class or an assessment they can already see to their own calendar. Each
 * row points at exactly one of the two (the other column stays null), and is
 * removed with it. Following never widens access: the feed re-checks the
 * class's / assessment's policy for each row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_follows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_session_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'class_session_id']);
            $table->unique(['user_id', 'assessment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_follows');
    }
};
