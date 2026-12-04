<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Assessment;
use App\Models\User;

/**
 * An assessment is owned by the teacher who created it (`teacher_id`). Same
 * rule as AnnualPlan: only the owning teacher writes, director/psychopedagogue
 * get read-only, school-wide visibility.
 */
class AssessmentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Assessment $assessment): bool
    {
        if (! $this->sharesSchool($user, $assessment)) {
            return false;
        }

        return $this->isOwner($user, $assessment)
            || $user->hasAnyRole(Role::schoolWideValues());
    }

    /**
     * «Seguir» (screen 21, PA-124, ClickUp 1dfd3mc56kp): adding it to one's
     * own calendar never widens access — only who can already see it: whoever
     * may open it, or whoever sees it listed in its group's «Evaluaciones»
     * (`GET /groups/{group}/assessments` lists every assessment of a group
     * its viewer may see). The calendar shows the same as that list: what,
     * when, group and subject — never results.
     */
    public function follow(User $user, Assessment $assessment): bool
    {
        if (! $this->sharesSchool($user, $assessment)) {
            return false;
        }

        return $this->view($user, $assessment)
            || ($assessment->group !== null && $user->can('view', $assessment->group));
    }

    /**
     * «Mis evaluaciones» (ClickUp 1dfd3mc6fjv): a teacher's own accumulated assessments.
     * Psicopedagogía and Dirección see them from the group and the student
     * instead, so they have no such list.
     */
    public function listOwn(User $user): bool
    {
        return $user->hasRole(Role::Teacher->value);
    }

    /**
     * The assessments of a group (in its profile, «Programa y cobertura») and of a
     * student (in their profile), with filters (ClickUp 1dfd3mc6fjv, delivery
     * 2): Psicopedagogía and Dirección only, read-only. A teacher has «Mis
     * evaluaciones» instead. Whether the group or student itself is
     * visible is checked apart (GroupPolicy::view / StudentPolicy::view).
     */
    public function listSchoolWide(User $user): bool
    {
        return $user->hasAnyRole(Role::schoolWideValues());
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Role::Teacher->value);
    }

    public function update(User $user, Assessment $assessment): bool
    {
        return $this->sharesSchool($user, $assessment) && $this->isOwner($user, $assessment);
    }

    public function delete(User $user, Assessment $assessment): bool
    {
        return $this->sharesSchool($user, $assessment) && $this->isOwner($user, $assessment);
    }

    protected function isOwner(User $user, Assessment $assessment): bool
    {
        return $assessment->teacher_id === $user->id;
    }

    protected function sharesSchool(User $user, Assessment $assessment): bool
    {
        return $user->school_id === $assessment->school_id;
    }
}
