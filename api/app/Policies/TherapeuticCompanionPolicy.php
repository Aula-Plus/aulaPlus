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
 * What the companion does (`activity` of each row) is «el motivo del
 * acompañamiento»: direction never receives it, neither in the list nor in
 * the file (screen 10, P10-DEC-09; ClickUp 1dfd3mc4bge delivery 2, R2).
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
     * Whether the viewer gets `activity` — «el motivo del acompañamiento».
     * Psychopedagogy and the teachers who can open the student's file do;
     * direction does not, not even a director who also teaches. Whether the
     * viewer may see the companion at all is decided by the endpoint (viewAny
     * here, or StudentPolicy for the file).
     */
    public function viewActivity(User $user): bool
    {
        if ($user->hasRole(Role::Psychopedagogue->value)) {
            return true;
        }

        return $user->hasRole(Role::Teacher->value) && ! $user->hasRole(Role::Director->value);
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
