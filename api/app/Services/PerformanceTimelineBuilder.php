<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\Accommodation;
use App\Models\AccommodationInstanceOverride;
use App\Models\AssessmentResult;
use App\Models\AuditLog;
use App\Models\CalendarEvent;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Builds the student performance-timeline payload (docs/prompts/20-linea-
 * tiempo-alumno.md §1): the `results` line (from Session 6) plus a single
 * `marks` array aggregated from six sources built across Sessions 3, 6, 8, 9
 * and the pre-existing Barrier/CalendarEvent models.
 *
 * The clinical-profile gate decides which marks a given user sees — it is
 * re-evaluated here for the requesting user, never trusted from the client
 * (CLAUDE.md security rule 3, "Non-negotiable" in §Architecture):
 *
 *  - The clinical-profile gate (`view-clinical-profile`, i.e.
 *    StudentPolicy::viewClinicalProfile): the four clinical mark types
 *    (`accommodation_activated`, `accommodation_deactivated`,
 *    `accommodation_instance_override`, `barrier_registered`) are omitted
 *    entirely for a user who fails it — not returned as an empty list, simply
 *    absent, exactly like the rest of the clinical domain.
 *
 * `calendar_event` marks are school-level (never student-linked in the domain
 * model) and are always included — no gate.
 *
 * `marks` is always present as one flat array; what varies by authorization is
 * *which mark types it contains*, never whether the key exists.
 */
class PerformanceTimelineBuilder
{
    public function __construct(
        protected StudentGradeAccess $gradeAccess,
        protected ResultScales $resultScales,
        protected RubricTimeline $rubric,
    ) {}

    /**
     * @return array{results: Collection<int, AssessmentResult>, rubric_results: list<array<string, mixed>>, rubric_scales: list<array<string, mixed>>, numeric_grade_shown: bool, marks: array<int, array<string, mixed>>}
     */
    public function build(Student $student, User $user, ?string $from, ?string $to, ?int $subjectId = null): array
    {
        $school = School::query()->findOrFail($student->school_id);

        return [
            'results' => $this->results($student, $user, $from, $to, $subjectId),
            'rubric_results' => $this->rubricResults($student, $user, $from, $to, $subjectId),
            'rubric_scales' => $this->rubric->scalesPayload(
                $school,
                // Only the scales used inside the chart's window: levels from
                // another year never switch the axis of this one.
                $this->levelResults($student, $user)
                    ->when($from, fn (Builder $q) => $q->whereDate('assessments.administered_at', '>=', $from))
                    ->when($to, fn (Builder $q) => $q->whereDate('assessments.administered_at', '<=', $to))
                    ->distinct()
                    ->pluck('official_scale_levels.official_scale_id'),
                $this->rubric->groupsOf($student),
            ),
            'numeric_grade_shown' => (bool) $school->show_primary_numeric_grade,
            'marks' => $this->marks($student, $user, $from, $to),
        ];
    }

    /**
     * The «Escala de rúbrica» line (PA-088, ClickUp 1dfd3mc6exj): the
     * results the viewer may see that were recorded as a scale level, in the
     * same window, subject filter and order as the numeric line. Each point is
     * the level itself; the number next to it, when the school shows one, is
     * data only (ResultScales::numericGradeFor) and never places the point.
     *
     * @return list<array<string, mixed>>
     */
    protected function rubricResults(Student $student, User $user, ?string $from, ?string $to, ?int $subjectId): array
    {
        $school = School::query()->findOrFail($student->school_id);
        $equivalences = $this->resultScales->equivalences($school);

        return $this->levelResults($student, $user)
            ->when($from, fn (Builder $q) => $q->whereDate('assessments.administered_at', '>=', $from))
            ->when($to, fn (Builder $q) => $q->whereDate('assessments.administered_at', '<=', $to))
            ->when($subjectId, fn (Builder $q) => $q->where('assessments.subject_id', $subjectId))
            ->orderBy('assessments.administered_at')
            ->orderBy('assessment_results.id')
            ->select('assessment_results.*', 'official_scale_levels.official_scale_id')
            ->with('assessment')
            ->get()
            ->map(fn (AssessmentResult $result): array => [
                'assessment_id' => $result->assessment_id,
                'assessment_type' => $result->assessment->type->value,
                'administered_at' => $result->assessment->administered_at?->toDateString(),
                'scale_id' => (int) $result->official_scale_id,
                'scale_level_id' => $result->official_scale_level_id,
                'numeric_grade' => $this->resultScales->numericGradeFor($result, $school, $equivalences)['value'],
            ])
            ->values()
            ->all();
    }

    /**
     * The student's level results the viewer may see (StudentGradeAccess),
     * joined with their assessment and level.
     *
     * @return \Illuminate\Database\Eloquent\Builder<AssessmentResult>
     */
    protected function levelResults(Student $student, User $user)
    {
        return $this->gradeAccess->restrict(
            AssessmentResult::query()
                ->where('assessment_results.student_id', $student->id)
                ->whereNotNull('assessment_results.official_scale_level_id')
                ->join('assessments', 'assessments.id', '=', 'assessment_results.assessment_id')
                ->join('official_scale_levels', 'official_scale_levels.id', '=', 'assessment_results.official_scale_level_id'),
            $user,
            $student,
        );
    }

    /**
     * The performance line itself: reuses the Session 6 rule
     * (GET /students/{student}/results) — ordered by the parent assessment's
     * `administered_at`, filtered to the window. An optional `$subjectId`
     * narrows the line to a single subject (default: all subjects).
     *
     * @return Collection<int, AssessmentResult>
     */
    protected function results(Student $student, User $user, ?string $from, ?string $to, ?int $subjectId = null): Collection
    {
        return $this->gradeAccess->restrict(
            AssessmentResult::query()
                ->where('assessment_results.student_id', $student->id)
                // The «Nota de 1 a 10» line: a result recorded as a scale level
                // (Primaria) has no number and is never placed on it by an
                // invented conversion (PA-088, ClickUp 1dfd3mc4bgg).
                ->whereNotNull('assessment_results.score')
                ->join('assessments', 'assessments.id', '=', 'assessment_results.assessment_id'),
            $user,
            $student,
        )
            ->when($from, fn (Builder $q) => $q->whereDate('assessments.administered_at', '>=', $from))
            ->when($to, fn (Builder $q) => $q->whereDate('assessments.administered_at', '<=', $to))
            ->when($subjectId, fn (Builder $q) => $q->where('assessments.subject_id', $subjectId))
            ->orderBy('assessments.administered_at')
            ->orderBy('assessment_results.id')
            ->select('assessment_results.*')
            ->with('assessment')
            ->get();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function marks(Student $student, User $user, ?string $from, ?string $to): array
    {
        /** @var Collection<int, array{date: Carbon, mark: array<string, mixed>}> $entries */
        $entries = collect();

        // Parse the window bounds once (not once per row) for the PHP-filtered
        // sources; the query-filtered sources use the raw strings via whereDate.
        $fromBound = $from !== null ? Carbon::parse($from)->startOfDay() : null;
        $toBound = $to !== null ? Carbon::parse($to)->endOfDay() : null;

        if (Gate::forUser($user)->allows('view-clinical-profile', $student)) {
            $this->appendClinicalMarks($entries, $student, $fromBound, $toBound);
        }

        $this->appendCalendarEvents($entries, $from, $to);

        // Single flat array, chronological. All mark dates are UTC ISO-8601, so
        // sorting by the underlying Carbon keeps sources interleaved by time.
        return $entries
            ->sortBy(fn (array $entry) => $entry['date'])
            ->values()
            ->map(fn (array $entry) => [
                ...$entry['mark'],
                'date' => $entry['date']->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The four mark types gated behind `view-clinical-profile`.
     *
     * @param  Collection<int, array{date: Carbon, mark: array<string, mixed>}>  $entries
     */
    protected function appendClinicalMarks(Collection $entries, Student $student, ?Carbon $from, ?Carbon $to): void
    {
        // withTrashed(): a deactivation/override event inside the window must
        // still surface even if the accommodation was soft-deleted afterwards
        // — same treatment as the audit-backed StudentHistoryController.
        $accommodations = $student->accommodations()->withTrashed()->get();
        $accommodationIds = $accommodations->pluck('id');

        // accommodation_activated — the accommodation's own created_at, or
        // for a direction proposal the moment psychopedagogy confirmed it. An
        // unconfirmed proposal was never activated (activatedAt() is null).
        foreach ($accommodations as $accommodation) {
            $activatedAt = $accommodation->activatedAt();

            if ($this->inRange($activatedAt, $from, $to)) {
                $entries->push([
                    'date' => $activatedAt,
                    'mark' => [
                        'type' => 'accommodation_activated',
                        'accommodation_id' => $accommodation->id,
                    ],
                ]);
            }
        }

        // accommodation_deactivated — no `deactivated_at` column exists; it is
        // derived from the audit trail (Session 3): an `updated` log on the
        // Accommodation whose diff flips `active` from true to false. The mark
        // date is that log's created_at.
        $deactivationLogs = AuditLog::query()
            ->where('auditable_type', Accommodation::class)
            ->whereIn('auditable_id', $accommodationIds)
            ->where('action', AuditAction::Updated)
            ->get();

        foreach ($deactivationLogs as $log) {
            $active = $log->changes['active'] ?? null;

            // before truthy, after falsy — booleans round-trip through the JSON
            // cast, but stay tolerant of 1/0 storage.
            if ($active !== null && ($active['before'] ?? null) && ! ($active['after'] ?? null)
                && $this->inRange($log->created_at, $from, $to)) {
                $entries->push([
                    'date' => $log->created_at,
                    'mark' => [
                        'type' => 'accommodation_deactivated',
                        'accommodation_id' => $log->auditable_id,
                    ],
                ]);
            }
        }

        // accommodation_instance_override — Session 8. `reason` is clinical
        // content, only ever reached inside this gated branch.
        $overrides = AccommodationInstanceOverride::query()
            ->whereIn('accommodation_id', $accommodationIds)
            ->get();

        foreach ($overrides as $override) {
            if ($this->inRange($override->created_at, $from, $to)) {
                $entries->push([
                    'date' => $override->created_at,
                    'mark' => [
                        'type' => 'accommodation_instance_override',
                        'accommodation_id' => $override->accommodation_id,
                        'assessment_id' => $override->assessment_id,
                        'reason' => $override->reason,
                    ],
                ]);
            }
        }

        // barrier_registered — the barrier's created_at.
        foreach ($student->barriers()->withTrashed()->get() as $barrier) {
            if ($this->inRange($barrier->created_at, $from, $to)) {
                $entries->push([
                    'date' => $barrier->created_at,
                    'mark' => [
                        'type' => 'barrier_registered',
                        'barrier_id' => $barrier->id,
                    ],
                ]);
            }
        }
    }

    /**
     * calendar_event — every school-level event in the window. The model has
     * no student/group link (it is school-wide by design), so no such link is
     * invented; the event's `start_at` is used as the mark date.
     *
     * @param  Collection<int, array{date: Carbon, mark: array<string, mixed>}>  $entries
     */
    protected function appendCalendarEvents(Collection $entries, ?string $from, ?string $to): void
    {
        $events = CalendarEvent::query()
            // Only the dates the whole school sees: a meeting is private to
            // its invitees (screen 21 red line), so it never becomes a mark.
            ->institutional()
            // `start_at` is stored in UTC: bound by the school's local days so
            // an event at 22:00 in Montevideo stays on its own day.
            ->when($from, fn (Builder $q) => $q->where('start_at', '>=', SchoolTime::startOfDay($from)))
            ->when($to, fn (Builder $q) => $q->where('start_at', '<', SchoolTime::startOfDay(CarbonImmutable::parse($to)->addDay())))
            ->get();

        foreach ($events as $event) {
            $entries->push([
                'date' => $event->start_at,
                'mark' => [
                    'type' => 'calendar_event',
                    'calendar_event_id' => $event->id,
                    'title' => $event->title,
                ],
            ]);
        }
    }

    /**
     * Inclusive date-window test used for the sources filtered in PHP
     * (small, relation-loaded collections). The bounds are pre-parsed by the
     * caller ($from at start-of-day, $to at end-of-day) so the behaviour matches
     * the query-level `whereDate` used for the larger sources.
     */
    protected function inRange(?Carbon $date, ?Carbon $from, ?Carbon $to): bool
    {
        if ($date === null) {
            return false;
        }

        if ($from !== null && $date->lt($from)) {
            return false;
        }

        if ($to !== null && $date->gt($to)) {
            return false;
        }

        return true;
    }
}
