<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Student;
use App\Models\TherapeuticCompanion;
use App\Models\User;

/**
 * Screen 10 › Acompañantes (ClickUp 1dfd3mc4bge). Psychopedagogy assigns,
 * edits and ends (an end date, never a delete) and reads the history;
 * direction reads the current list — who comes in, whom they accompany, which
 * days, how many hours, for which subject and when. A teacher never reads the
 * list (P10-ACO-01): they see the current companions of a student they can
 * view in the file (StudentTrackingResource), with their role rows.
 *
 * What the companion does (`activity` of each row) is the companion's role
 * with the student, not «el motivo del acompañamiento»: direction reads the
 * full rows too, like the teacher (Eitán, 03/12; ClickUp 1dfd3mc4bge
 * delivery 2, resumen v3 R2). «El motivo» is a separate field that does not
 * exist yet.
 * Tenant and role are both checked (defence in depth over SchoolScope).
 */
class TherapeuticCompanionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Psychopedagogue->value, Role::Director->value]);
    }

    /** Ended companions (the student's history) are psychopedagogy's alone. */
    public function viewHistory(User $user): bool
    {
        return $user->hasRole(Role::Psychopedagogue->value);
    }

    /**
     * Whether the viewer gets `activity` — what the companion does with the
     * student. Psychopedagogy, direction and the teachers who can open the
     * student's file do (Eitán, 03/12). Whether the viewer may see the
     * companion at all is decided by the endpoint (viewAny here, or
     * StudentPolicy for the file); a user without any of these roles gets no
     * `activity`.
     */
    public function viewActivity(User $user): bool
    {
        return $user->hasAnyRole([
            Role::Psychopedagogue->value,
            Role::Director->value,
            Role::Teacher->value,
        ]);
    }

    public function create(User $user, Student $student): bool
    {
        return $user->school_id === $student->school_id
            && $user->hasRole(Role::Psychopedagogue->value);
    }

    public function update(User $user, TherapeuticCompanion $companion): bool
    {
        return $user->school_id === $companion->school_id
            && $user->hasRole(Role::Psychopedagogue->value);
    }

    public function end(User $user, TherapeuticCompanion $companion): bool
    {
        return $this->update($user, $companion);
    }
}
