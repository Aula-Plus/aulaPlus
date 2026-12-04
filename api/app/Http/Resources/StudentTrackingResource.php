<?php

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\Accommodation;
use App\Models\Barrier;
use App\Models\Student;
use App\Models\TherapeuticCompanion;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The student tracking/profile aggregator (docs/prompts/04-seguimiento-
 * institucional.md §2). Wraps a plain array assembled by
 * StudentTrackingController (student model + the small, individually cached
 * query results) — see that controller for why the *raw* data is cached but
 * the role-based filtering below is not.
 *
 * Field-level gating follows the exact same pattern as StudentResource
 * (CLAUDE.md security rule 11): clinical detail (accommodations, barriers)
 * is only included for a user who passes
 * StudentPolicy::viewClinicalProfile — everyone else (e.g. a teacher who
 * teaches the student but isn't director/psychopedagogue) still gets a count
 * only, never the underlying clinical content. This is deliberately re-checked
 * on every request rather than baked into the cached payload, so the 60s
 * application cache can never leak clinical detail across roles.
 *
 * Accommodations are filtered per request through Accommodation::visibleTo
 * (ClickUp 86e3dpbwy follow-up): a teacher only gets the general ones and those
 * scoped to a subject they teach the student — a subject-specific one never
 * reaches the teachers of other subjects, not even as a chip or in the count.
 * For those, the teacher gets AccommodationSupportChipResource (name, start
 * date, subjects, assessment types) — never origin, validator or review date.
 *
 * Open alerts are filtered per alert through Alert::isVisibleTo() — the same
 * rule as AlertPolicy::view — so a teacher sees the sustained-low-performance
 * alerts addressed to them (ClickUp 86e3jpzcv), and a role that is not yet a
 * recipient sees neither the alert nor counts it. `alerts` stays absent for a
 * teacher with nothing visible, as before.
 *
 * @mixin array{
 *     student: Student,
 *     assessments: iterable,
 *     accommodations: iterable,
 *     barriers: iterable,
 *     comments: iterable,
 *     alerts: iterable,
 *     comment_trends: array<int, array<string, mixed>>,
 *     private_notes_signal: bool,
 *     by_subject: array<int, array<string, mixed>>,
 *     overall_average: float|null,
 *     grades: array<int, array<string, mixed>>,
 *     grades_truncated: bool,
 *     grades_view: array<string, mixed>,
 * }
 */
class StudentTrackingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Student $student */
        $student = $this->resource['student'];
        $user = $request->user();

        $canViewClinicalProfile = Gate::forUser($user)->allows('view-clinical-profile', $student);

        $visibleComments = collect($this->resource['comments'])
            ->filter(fn ($comment) => $comment->isVisibleTo($user))
            ->values();

        $accommodations = $this->visibleAccommodations(collect($this->resource['accommodations']), $user);
        $barriers = collect($this->resource['barriers']);
        // Each accommodation names the student's active barriers it is linked
        // to (ClickUp 1dfd3mc4bgc, Eitán 17/11: wherever an accommodation is
        // shown, a linked barrier is marked). Only barriers the viewer already
        // gets in `support_chips.barriers`, so nobody sees more than before.
        $barrierLinks = $this->barrierLinks($accommodations, $barriers);
        $openAlerts = EloquentCollection::make($this->resource['alerts']);
        $alerts = $openAlerts
            ->filter(fn ($alert) => $alert->isVisibleTo($user))
            ->values()
            ->load(AlertResource::RELATIONS)
            // Just checked: spare AlertResource's `can` flags re-running the
            // visibility query per alert. These are fresh instances hydrated
            // per request, so the mark never outlives it.
            ->each(fn ($alert) => $alert->markVisibleTo($user));
        // Same rule as Alert::scopeCountableFor(): legacy alerts are still
        // counted for everyone, new ones only once they reach this viewer.
        $openAlertsCount = $openAlerts
            ->filter(fn ($alert) => $alert->recipients === null || $alerts->contains($alert))
            ->count();

        return [
            'student' => new StudentResource($student),
            'recent_assessments' => AssessmentSummaryResource::collection($this->resource['assessments']),
            'accommodations' => $this->when(
                $canViewClinicalProfile,
                // «Propuesta de …» / «Confirmó …» names in one query each,
                // not one per row.
                fn () => EloquentCollection::make($accommodations)
                    ->load(['proposedBy', 'reviewedBy'])
                    ->map(fn (Accommodation $accommodation): array => [
                        ...(new AccommodationResource($accommodation))->resolve($request),
                        'barriers' => $barrierLinks->get($accommodation->id, []),
                    ])
                    ->values()
            ),
            'accommodations_count' => $accommodations->count(),
            'barriers' => $this->when(
                $canViewClinicalProfile,
                fn () => BarrierResource::collection($barriers)
            ),
            'barriers_count' => $barriers->count(),
            // Team-facing summary (no diagnosis) — readable by anyone who can view
            // the student; null until psychopedagogy confirms it.
            'team_summary' => $student->teamSummary(),
            // What to apply, since when and where (no report, validator, review
            // date or clinical detail) so a teacher knows whether a support
            // applies in their class, never the clinical record behind it (the
            // full `accommodations`/`barriers` above stay gated).
            'support_chips' => [
                'accommodations' => $accommodations
                    ->map(fn (Accommodation $accommodation): array => [
                        ...(new AccommodationSupportChipResource($accommodation))->resolve($request),
                        'barriers' => $barrierLinks->get($accommodation->id, []),
                    ])
                    ->values(),
                'barriers' => $barriers
                    ->map(fn ($b) => ['id' => $b->id, 'label' => $b->description])->values(),
            ],
            'recent_comments' => CommentResource::collection($visibleComments),
            // Recurrence mark: psychopedagogy/direction only (absent for a
            // teacher, since the number anchors). A mark, not an alert.
            'comment_trends' => $this->when(
                $user->hasAnyRole(Role::schoolWideValues()),
                fn () => $this->resource['comment_trends'] ?? []
            ),
            // The viewer's own private signal (ClickUp 86e3qkwnv): true only
            // when THEIR "solo quien escribe" notes on this student reached the
            // school's trend threshold. Computed per viewer, so it is never
            // true for anyone but the author; no count, no categories.
            'private_notes_signal' => (bool) ($this->resource['private_notes_signal'] ?? false),
            'alerts' => $this->when(
                $canViewClinicalProfile || $alerts->isNotEmpty(),
                fn () => AlertResource::collection($alerts)
            ),
            'open_alerts_count' => $openAlertsCount,
            // «Acompañante terapéutico» (screen 10, ClickUp 1dfd3mc4bge): who
            // accompanies the student now, with weekly hours, days and their
            // role for this student (rows of subject, moment and what the
            // companion does). Everyone who sees the file gets it, but
            // direction never gets what the companion does — «el motivo del
            // acompañamiento» (TherapeuticCompanionPolicy::viewActivity,
            // CLAUDE.md rule 11). Ended companions are history, kept for
            // psychopedagogy's Acompañantes tab. Read per request, never from
            // the shared cache.
            'therapeutic_companions' => $this->companions(
                $student,
                Gate::forUser($user)->allows('viewActivity', TherapeuticCompanion::class),
            ),
            // Role-filtered upstream (StudentGradeAccess): a teacher only gets the
            // subjects they teach unless direction opened more, and no general
            // average at all while limited to their own subjects.
            'overall_average' => $this->resource['overall_average'],
            'by_subject' => $this->resource['by_subject'],
            // The most recent visible grades only (StudentTrackingController::
            // GRADES_LIMIT); `grades_truncated` says when older ones were left
            // out. The aggregates above always cover every visible grade. Each
            // grade carries `accommodations` ({id, label} only): the ones in
            // force that day for that instance that this viewer may see.
            'grades' => $this->resource['grades'],
            'grades_truncated' => $this->resource['grades_truncated'],
            'grades_view' => $this->resource['grades_view'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function companions(Student $student, bool $withActivity): array
    {
        return $student->therapeuticCompanions()->current()->with('specifications.subject:id,name')->orderBy('name')->get()
            ->map(fn (TherapeuticCompanion $companion): array => [
                'id' => $companion->id,
                'name' => $companion->name,
                'weekly_hours' => $companion->weekly_hours,
                'days' => $companion->days,
                'specifications' => $companion->presentSpecifications($withActivity),
            ])->values()->all();
    }

    /**
     * Accommodation id => the active barriers linked to it, as {id, label}
     * (one pivot query for the whole list). Inactive barriers are left out:
     * they are not in the barrier list this viewer gets either.
     *
     * @param  Collection<int, Accommodation>  $accommodations
     * @param  Collection<int, Barrier>  $barriers
     * @return Collection<int, list<array{id: int, label: string}>>
     */
    protected function barrierLinks(Collection $accommodations, Collection $barriers): Collection
    {
        if ($accommodations->isEmpty() || $barriers->isEmpty()) {
            return collect();
        }

        $labels = $barriers->mapWithKeys(fn ($barrier): array => [$barrier->id => $barrier->description]);

        return DB::table('barrier_accommodation')
            ->whereIn('accommodation_id', $accommodations->pluck('id')->all())
            ->whereIn('barrier_id', $labels->keys()->all())
            ->orderBy('barrier_id')
            ->get(['accommodation_id', 'barrier_id'])
            ->groupBy('accommodation_id')
            ->map(fn (Collection $rows): array => $rows
                ->map(fn ($row): array => ['id' => (int) $row->barrier_id, 'label' => $labels[$row->barrier_id]])
                ->values()
                ->all());
    }

    /**
     * The accommodations the viewer may see, via the single visibility rule
     * (Accommodation::scopeVisibleTo) — one query for the whole list.
     *
     * @param  Collection<int, Accommodation>  $accommodations
     * @return Collection<int, Accommodation>
     */
    protected function visibleAccommodations(Collection $accommodations, User $user): Collection
    {
        if ($accommodations->isEmpty()) {
            return $accommodations;
        }

        $visibleIds = Accommodation::query()
            ->whereKey($accommodations->pluck('id')->all())
            ->visibleTo($user)
            ->pluck('id');

        return $accommodations
            ->filter(fn (Accommodation $accommodation): bool => $visibleIds->contains($accommodation->id))
            ->values();
    }
}
