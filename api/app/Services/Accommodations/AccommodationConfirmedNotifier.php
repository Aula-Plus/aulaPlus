<?php

namespace App\Services\Accommodations;

use App\Enums\Role;
use App\Models\Accommodation;
use App\Models\User;
use App\Notifications\AccommodationConfirmedNotification;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tells the teachers an accommodation reaches that it is now in force (screen
 * 22, ClickUp 1dfd3mc4bgw): when psychopedagogy confirms a direction proposal,
 * approves a proposal read from a report, or registers an accommodation
 * already in force.
 *
 * Recipients are the teachers who teach the student's groups AND may see this
 * accommodation (Accommodation::isVisibleTo: a general one reaches every
 * teacher of the student; one scoped to subjects only those who teach them).
 * The person who made it effective is never notified about their own action,
 * and disabled accounts are skipped. Switching an accommodation on, or widening
 * it to another subject, tells only the teachers who start seeing it; nobody
 * gets the notice twice for the same accommodation.
 * Runs after the commit, so a rolled-back confirmation never notifies anyone.
 */
class AccommodationConfirmedNotifier
{
    public function notify(Accommodation $accommodation, User $actor): void
    {
        $this->notifyNewViewers($accommodation, $actor, []);
    }

    /**
     * The teachers who could see the accommodation in force right now, by id.
     * Taken before an edit, so {@see notifyNewViewers()} can tell who starts
     * seeing it (ClickUp 1dfd3mc4bgw, delivery 2).
     *
     * @return list<int>
     */
    public function currentViewerIds(Accommodation $accommodation): array
    {
        if (! $accommodation->isEffective()) {
            return [];
        }

        return $this->teachersWhoSee($accommodation)->modelKeys();
    }

    /**
     * After an edit that switched the accommodation on, or widened it to
     * another subject: tells each teacher who now sees it in force and did not
     * before (ClickUp 1dfd3mc4bgw, delivery 2, Eitán 14/11). Whoever already
     * saw it, or already got the notice for it, gets no second one.
     *
     * @param  list<int>  $previousViewerIds  {@see currentViewerIds()} before the edit
     */
    public function notifyNewViewers(Accommodation $accommodation, User $actor, array $previousViewerIds): void
    {
        DB::afterCommit(function () use ($accommodation, $actor, $previousViewerIds): void {
            $accommodation->refresh();

            if (! $accommodation->isEffective()) {
                return;
            }

            $skip = array_flip([...$previousViewerIds, $actor->getKey()]);
            $candidates = $this->teachersWhoSee($accommodation)
                ->reject(fn (User $teacher): bool => isset($skip[$teacher->getKey()]));

            // `notifications.data` is a text column: the ids are read in PHP,
            // only for the few candidates, so it works the same on any driver.
            $alreadyNotified = DB::table('notifications')
                ->where('type', AccommodationConfirmedNotification::class)
                ->where('notifiable_type', (new User)->getMorphClass())
                ->whereIn('notifiable_id', $candidates->modelKeys())
                ->get(['notifiable_id', 'data'])
                ->filter(fn (object $row): bool => (json_decode((string) $row->data, true)['accommodation_id'] ?? null) === $accommodation->id)
                ->mapWithKeys(fn (object $row): array => [(int) $row->notifiable_id => true])
                ->all();

            $candidates
                ->reject(fn (User $teacher): bool => isset($alreadyNotified[$teacher->getKey()]))
                ->each(fn (User $teacher) => $teacher->notify(new AccommodationConfirmedNotification($accommodation)));
        });
    }

    /**
     * @return Collection<int, User>
     */
    protected function teachersWhoSee(Accommodation $accommodation): Collection
    {
        return User::query()
            ->where('school_id', $accommodation->school_id)
            ->whereNull('disabled_at')
            ->role(Role::Teacher->value)
            ->whereExists(fn (QueryBuilder $teaches) => $teaches
                ->selectRaw('1')
                ->from('group_teacher')
                ->join('group_student', 'group_student.group_id', '=', 'group_teacher.group_id')
                ->whereColumn('group_teacher.teacher_id', 'users.id')
                ->where('group_student.student_id', $accommodation->student_id))
            ->get()
            ->filter(fn (User $teacher) => $accommodation->isVisibleTo($teacher))
            ->values();
    }
}
