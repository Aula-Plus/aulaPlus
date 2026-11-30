<?php

namespace App\Services\Calendar;

use App\Models\Assessment;
use App\Models\CalendarFollow;
use App\Models\ClassSession;
use App\Models\User;

/**
 * «Seguir» (screen 21, PA-124, ClickUp 1dfd3mc56kp entrega 2): any role adds
 * a class or an assessment it can already see to its own calendar, and may
 * stop following it. Callers authorize (`follow` on the class's / assessment's
 * policy, the same rule as `view`); the feed re-checks that policy per row, so
 * losing access to a class also takes it out of the calendar.
 */
class Follows
{
    public function follow(User $user, ClassSession|Assessment $item): void
    {
        CalendarFollow::query()->firstOrCreate([
            'user_id' => $user->id,
            $this->column($item) => $item->id,
        ]);
    }

    public function unfollow(User $user, ClassSession|Assessment $item): void
    {
        CalendarFollow::query()
            ->where('user_id', $user->id)
            ->where($this->column($item), $item->id)
            ->delete();
    }

    public function isFollowing(User $user, ClassSession|Assessment $item): bool
    {
        return CalendarFollow::query()
            ->where('user_id', $user->id)
            ->where($this->column($item), $item->id)
            ->exists();
    }

    /**
     * Ids of the classes the user follows.
     *
     * @return list<int>
     */
    public function classSessionIds(User $user): array
    {
        return $this->ids($user, 'class_session_id');
    }

    /**
     * Ids of the assessments the user follows.
     *
     * @return list<int>
     */
    public function assessmentIds(User $user): array
    {
        return $this->ids($user, 'assessment_id');
    }

    /**
     * @return list<int>
     */
    protected function ids(User $user, string $column): array
    {
        return CalendarFollow::query()
            ->where('user_id', $user->id)
            ->whereNotNull($column)
            ->pluck($column)
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    protected function column(ClassSession|Assessment $item): string
    {
        return $item instanceof ClassSession ? 'class_session_id' : 'assessment_id';
    }
}
