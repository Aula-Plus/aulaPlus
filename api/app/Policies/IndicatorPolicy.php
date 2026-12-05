<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Indicator;
use App\Models\User;

/**
 * An indicator (screen 30 «Indicadores»).
 *
 * Screen 30 «Indicadores y cruces» is only for Psicopedagogía and Dirección,
 * who both create and edit (P30-DAT/IND/CRU/GRA-01: a teacher does not enter).
 * Only viewResults grants a teacher, for an indicator with «+ Docentes»; tenant isolation is checked here as well
 * as by the SchoolScope (defence in depth).
 */
class IndicatorPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfScreen($user);
    }

    public function view(User $user, Indicator $indicator): bool
    {
        return $this->sharesSchool($user, $indicator) && $this->isStaffOfScreen($user);
    }

    /**
     * See the indicator's result where the school chose to show it — the
     * student file and the group profile (ClickUp 1dfd3mc4bgp, second
     * delivery). Psicopedagogía and Dirección always; a teacher only when the
     * indicator has «+ Docentes» on (P30-IND-03), and then only for students
     * and groups StudentPolicy/GroupPolicy already let them see. Never the
     * crossings (CrossingPolicy), never this screen.
     */
    public function viewResults(User $user, Indicator $indicator): bool
    {
        if (! $this->sharesSchool($user, $indicator)) {
            return false;
        }

        return $this->isStaffOfScreen($user)
            || ($indicator->teacher_visible && $user->hasRole(Role::Teacher->value));
    }

    public function create(User $user): bool
    {
        return $this->isStaffOfScreen($user);
    }

    public function update(User $user, Indicator $indicator): bool
    {
        return $this->sharesSchool($user, $indicator) && $this->isStaffOfScreen($user);
    }

    public function delete(User $user, Indicator $indicator): bool
    {
        return $this->sharesSchool($user, $indicator) && $this->isStaffOfScreen($user);
    }

    protected function isStaffOfScreen(User $user): bool
    {
        return $user->hasAnyRole([Role::Psychopedagogue->value, Role::Director->value]);
    }

    protected function sharesSchool(User $user, Indicator $indicator): bool
    {
        return $user->school_id === $indicator->school_id;
    }
}
