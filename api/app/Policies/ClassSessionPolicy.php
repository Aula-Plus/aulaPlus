<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ClassSession;
use App\Models\User;

/**
 * ClassSession has no `teacher_id`/creator column of its own (see
 * docs/prompts/01-modelo-dominio-multitenancy.md — the field isn't in the
 * table). Assumption (documented in the PR): "the owning teacher" for a
 * class session is the teacher who leads its Group (group_teacher pivot),
 * consistent with how Group ownership is checked everywhere else in this
 * session. Director/psychopedagogue get read-only, school-wide visibility.
 *
 * Since ClickUp 1dfd3mc4bgh a class may carry its `subject_id`: then only the
 * teacher assigned that subject in the group owns it (a group with several
 * teachers no longer lets one edit another's class). A class without a
 * subject keeps the previous rule (any teacher who leads the group).
 */
class ClassSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ClassSession $classSession): bool
    {
        if (! $this->sharesSchool($user, $classSession)) {
            return false;
        }

        return $this->isOwner($user, $classSession)
            || $user->hasAnyRole(Role::schoolWideValues());
    }

    /**
     * «Seguir» (screen 21, PA-124, ClickUp 1dfd3mc56kp): adding it to one's
     * own calendar never widens access — only who can already see it.
     */
    public function follow(User $user, ClassSession $classSession): bool
    {
        return $this->view($user, $classSession);
    }

    /**
     * «Mis clases» (ClickUp 1dfd3mc6fjv): a teacher's own accumulated classes.
     * Psicopedagogía and Dirección see them from the group and the student
     * instead, so they have no such list.
     */
    public function listOwn(User $user): bool
    {
        return $user->hasRole(Role::Teacher->value);
    }

    /**
     * The classes of a group (in its profile, «Programa y cobertura») and of a
     * student (in their profile), with filters (ClickUp 1dfd3mc6fjv, delivery
     * 2): Psicopedagogía and Dirección only, read-only. A teacher has «Mis
     * clases» instead. Whether the group or student itself is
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

    public function update(User $user, ClassSession $classSession): bool
    {
        return $this->sharesSchool($user, $classSession) && $this->isOwner($user, $classSession);
    }

    /**
     * Closing a class («Todo / Una parte / Nada», screen 15) is the owning
     * teacher's — Psicopedagogía and Dirección only read it.
     */
    public function close(User $user, ClassSession $classSession): bool
    {
        return $this->update($user, $classSession);
    }

    public function delete(User $user, ClassSession $classSession): bool
    {
        return $this->sharesSchool($user, $classSession) && $this->isOwner($user, $classSession);
    }

    protected function isOwner(User $user, ClassSession $classSession): bool
    {
        $classSession->loadMissing(['group', 'subject']);

        if ($classSession->subject !== null) {
            return $user->teachesSubjectInGroup($classSession->group, $classSession->subject);
        }

        return $user->teachesGroup($classSession->group);
    }

    protected function sharesSchool(User $user, ClassSession $classSession): bool
    {
        return $user->school_id === $classSession->school_id;
    }
}
