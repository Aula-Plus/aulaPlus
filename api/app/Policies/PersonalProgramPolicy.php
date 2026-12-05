<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\PersonalProgram;
use App\Models\Student;
use App\Models\User;

/**
 * PTP/PEI (screen 06, ClickUp 1dfd3mc4bgc delivery 4, PA-177).
 *
 * - The school's list («PTP del colegio») is psychopedagogy's: it lives in
 *   «Ajustes y PTP», which no other role enters (P06-DEC-07, red line: a list
 *   of names with their PTP type is a roster no teacher may see).
 * - Psychopedagogy creates a PTP choosing the co-responsible teacher (R7).
 *   Creating it from the planning (the teacher) is delivery 5.
 * - Psychopedagogy and the co-responsible teacher both read and edit it (R6),
 *   with no proposal/confirmation step. Direction reads it, without editing.
 *   Any other teacher gets 403: the per-subject view for the student's other
 *   teachers comes with the planning (delivery 5). The co-responsible
 *   teacher loses the access when they stop teaching the student.
 * - `situation_summary` is written by psychopedagogy and read by
 *   psychopedagogy and direction — never the teacher, never the AI (R5,
 *   rule 11).
 *
 * Tenant and role are both checked (defence in depth over SchoolScope).
 */
class PersonalProgramPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::Psychopedagogue->value);
    }

    /** The PTPs of one student, in their file. */
    public function viewForStudent(User $user, Student $student): bool
    {
        if ($user->school_id !== $student->school_id) {
            return false;
        }

        return $user->hasAnyRole(Role::schoolWideValues()) || $user->hasRole(Role::Teacher->value);
    }

    public function view(User $user, PersonalProgram $program): bool
    {
        if ($user->school_id !== $program->school_id) {
            return false;
        }

        return $user->hasAnyRole(Role::schoolWideValues()) || $this->isCoTeacher($user, $program);
    }

    public function create(User $user, Student $student): bool
    {
        return $user->school_id === $student->school_id
            && $user->hasRole(Role::Psychopedagogue->value);
    }

    public function update(User $user, PersonalProgram $program): bool
    {
        if ($user->school_id !== $program->school_id) {
            return false;
        }

        return $user->hasRole(Role::Psychopedagogue->value) || $this->isCoTeacher($user, $program);
    }

    /** Who is co-responsible, and its type and date: psychopedagogy only. */
    public function manage(User $user, PersonalProgram $program): bool
    {
        return $user->school_id === $program->school_id
            && $user->hasRole(Role::Psychopedagogue->value);
    }

    /** «Síntesis de la situación»: psychopedagogy and direction only (R5). */
    public function viewSituationSummary(User $user): bool
    {
        return $user->hasAnyRole(Role::schoolWideValues());
    }

    /**
     * The co-responsible teacher, while they still teach the student: being
     * taken off the student's groups ends the access (rule 11), the same
     * check made when they are chosen (PersonalProgramController::coTeacher).
     */
    private function isCoTeacher(User $user, PersonalProgram $program): bool
    {
        if ($program->co_teacher_id === null
            || $program->co_teacher_id !== $user->id
            || ! $user->hasRole(Role::Teacher->value)) {
            return false;
        }

        $student = $program->student;

        return $student !== null && $user->teachesStudent($student);
    }
}
