<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PTP/PEI as a student's personal program, separate from the
 * accommodations (screen 06 «Ajustes y PTP», ClickUp 1dfd3mc4bgc delivery 4,
 * PA-177): a general part plus one part per subject.
 *
 * It has no end date: «vigente desde» and a yearly review (P06-PTP-03). The
 * co-responsible teacher edits it together with psychopedagogy (PA-177).
 * Every free text describes a minor's learning profile (CLAUDE.md rule 11);
 * `situation_summary` is read only by psychopedagogy and direction, never by
 * the teacher nor the AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->date('effective_from');
            // The teacher who is co-responsible with psychopedagogy (PA-177).
            $table->foreignId('co_teacher_id')->nullable()->constrained('users')->nullOnDelete();
            // General part (P06-PTP-04).
            $table->text('participants')->nullable();
            $table->text('strengths')->nullable();
            $table->text('prioritized_objectives')->nullable();
            $table->text('attendance_mode')->nullable();
            // Psychopedagogy and direction only.
            $table->text('situation_summary')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'student_id']);
        });

        Schema::create('personal_program_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('personal_program_id')->constrained()->cascadeOnDelete();
            // Subjects soft-delete, so the restriction only guards a hard delete.
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->text('objectives')->nullable();
            $table->text('contents')->nullable();
            $table->text('strategies')->nullable();
            $table->text('achievement_indicator')->nullable();
            // The open field the teacher fills: when it shows up in the regular
            // program and how it crosses the class.
            $table->text('teacher_notes')->nullable();
            $table->timestamps();

            $table->unique(['personal_program_id', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_program_parts');
        Schema::dropIfExists('personal_programs');
    }
};
