<?php

namespace App\Http\Controllers;

use App\Actions\Groups\BuildGroupAccommodationSummary;
use App\Enums\AuditAction;
use App\Http\Requests\GroupPerformanceTimelineRequest;
use App\Models\Accommodation;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\AuditLog;
use App\Models\Barrier;
use App\Models\CalendarEvent;
use App\Models\Group;
use App\Models\School;
use App\Models\Student;
use App\Services\GradeAccessRule;
use App\Services\RubricTimeline;
use App\Services\StudentGradeAccess;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only aggregators behind the "Perfil de grupo" screen
 * (docs/prompts/21-perfil-de-grupo.md). Both endpoints are strictly
 * aggregate: the group profile shows the class as a whole and NEVER a student
 * roster tied to sensitive data — "agregado por tipo, nunca nómina" (the red
 * line of pantalla 3). No response here carries a student identifier.
 */
class GroupProfileController extends Controller
{
    public function __construct(
        protected StudentGradeAccess $gradeAccess,
        protected RubricTimeline $rubric,
    ) {}

    /**
     * GET /api/v1/groups/{group}/accommodations-summary — active accommodations
     * of the group's students, aggregated by `type` (§1).
     *
     * Counted per viewer: a teacher only gets the general accommodations and
     * those of the subjects they teach (Accommodation::scopeVisibleTo, as in the
     * student file and the student list of GET /groups/{group}/tracking);
     * psychopedagogy and direction get the whole group. Grouped by the
     * free-text `type` (not `category`: two accommodations may share a category
     * yet be different concrete adjustments); `student_count` counts DISTINCT
     * students, not rows, and only effective accommodations are counted.
     */
    public function accommodationsSummary(Group $group, BuildGroupAccommodationSummary $summarize): JsonResponse
    {
        $this->authorize('view', $group);

        return response()->json($summarize($group, request()->user()));
    }

    /**
     * GET /api/v1/groups/{group}/performance-timeline?from=&to= — the group's
     * performance line plus aggregated marks (§2). Same authorization as
     * GET /groups/{group}/tracking (enforced by the FormRequest).
     */
    public function performanceTimeline(GroupPerformanceTimelineRequest $request, Group $group): JsonResponse
    {
        $from = $request->date('from');
        $to = $request->date('to');
        $user = $request->user();

        $students = $group->students()->get();
        $studentIds = $students->pluck('id');

        $gradeRule = $this->gradeAccess->forGroup($user, $group);
        $school = School::query()->findOrFail($group->school_id);

        return response()->json([
            'results' => $this->timelineResults($group, $gradeRule, $from, $to),
            // «Escala de rúbrica» (PA-088, ClickUp 1dfd3mc6exj): how many
            // students got each level in each assessment, and the scales whose
            // levels make the axis (empty outside Primaria).
            'rubric_results' => $this->rubricResults($group, $gradeRule, $from, $to),
            'rubric_scales' => $this->rubric->scalesPayload(
                $school,
                $this->levelResults($group, $gradeRule)->distinct()->pluck('official_scale_levels.official_scale_id'),
                collect([$group]),
            ),
            // PA-094: with the school's numeric grade switched off, the chart
            // offers no «Nota de 1 a 10» next to the rubric axis (Eitán, 03/12).
            'numeric_grade_shown' => (bool) $school->show_primary_numeric_grade,
            'marks' => $this->timelineMarks($group, $students, $studentIds, $user, $from, $to),
        ]);
    }

    /**
     * One point per Assessment of the group (not per time window): its
     * `average_score` is the mean of its AssessmentResults and `results_count`
     * how many students have a score loaded. An assessment with no results
     * loaded yet produces no point.
     *
     * The results counted are those the viewer may see (StudentGradeAccess): a
     * teacher limited to their own subject gets no point for another subject's
     * assessment — in a small group its average is nearly an individual grade.
     *
     * @return list<array<string, mixed>>
     */
    protected function timelineResults(Group $group, GradeAccessRule $gradeRule, $from, $to): array
    {
        // Only numeric results make a point on this line: a Primaria result
        // recorded as a scale level has no number and is never converted to
        // one (PA-088, ClickUp 1dfd3mc4bgg).
        $visible = fn ($query) => $gradeRule->apply($query)->whereNotNull('assessment_results.score');

        return Assessment::query()
            ->where('group_id', $group->id)
            ->when($from, fn ($query) => $query->whereDate('administered_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('administered_at', '<=', $to))
            ->withCount(['results' => $visible])
            ->withAvg(['results' => $visible], 'score')
            ->orderBy('administered_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Assessment $assessment): bool => $assessment->results_count > 0)
            ->map(fn (Assessment $assessment): array => [
                'assessment_id' => $assessment->id,
                'assessment_type' => $assessment->type->value,
                'administered_at' => $assessment->administered_at?->toDateString(),
                'average_score' => round((float) $assessment->results_avg_score, 2),
                'results_count' => $assessment->results_count,
            ])
            ->values()
            ->all();
    }

    /**
     * The rubric reading of the group line: levels are never averaged (that
     * would invent a conversion), so each assessment gives one point per level
     * reached, with how many students reached it — a count, never a student.
     * Same visibility as the numeric line (StudentGradeAccess).
     *
     * @return list<array<string, mixed>>
     */
    protected function rubricResults(Group $group, GradeAccessRule $gradeRule, $from, $to): array
    {
        return $this->levelResults($group, $gradeRule)
            ->when($from, fn ($query) => $query->whereDate('assessments.administered_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('assessments.administered_at', '<=', $to))
            ->groupBy('assessments.id', 'assessments.type', 'assessments.administered_at',
                'official_scale_levels.official_scale_id', 'assessment_results.official_scale_level_id')
            ->orderBy('assessments.administered_at')
            ->orderBy('assessments.id')
            ->orderBy('assessment_results.official_scale_level_id')
            ->selectRaw('assessments.id as assessment_id, assessments.type as assessment_type, '
                .'assessments.administered_at, official_scale_levels.official_scale_id as scale_id, '
                .'assessment_results.official_scale_level_id as scale_level_id, COUNT(*) as students_count')
            ->toBase()
            ->get()
            ->map(fn ($row): array => [
                'assessment_id' => (int) $row->assessment_id,
                'assessment_type' => $row->assessment_type,
                'administered_at' => $row->administered_at ? substr((string) $row->administered_at, 0, 10) : null,
                'scale_id' => (int) $row->scale_id,
                'scale_level_id' => (int) $row->scale_level_id,
                'students_count' => (int) $row->students_count,
            ])
            ->values()
            ->all();
    }

    /**
     * The group's level results the viewer may see, joined with their
     * assessment and level.
     *
     * @return Builder<AssessmentResult>
     */
    protected function levelResults(Group $group, GradeAccessRule $gradeRule)
    {
        return $gradeRule->apply(
            AssessmentResult::query()
                ->join('assessments', 'assessments.id', '=', 'assessment_results.assessment_id')
                ->join('official_scale_levels', 'official_scale_levels.id', '=', 'assessment_results.official_scale_level_id')
                ->where('assessments.group_id', $group->id)
        );
    }

    /**
     * The `marks` array: always present, but which mark TYPES it carries varies
     * by authorization (§2), exactly like the student timeline (Session 10).
     * Every mark is an aggregate count by (type, date) — never a point per
     * student, never a student identifier.
     *
     * @param  Collection<int, Student>  $students
     * @param  Collection<int, int>  $studentIds
     * @return list<array<string, mixed>>
     */
    protected function timelineMarks(Group $group, Collection $students, Collection $studentIds, $user, $from, $to): array
    {
        $marks = [];

        // Clinical marks (accommodation activate/deactivate, barrier) are
        // included as soon as the user passes view-clinical-profile for AT
        // LEAST ONE student of the group — the count is already aggregated, so
        // it exposes nothing that per-student filtering would protect.
        $canSeeClinical = $students->contains(
            fn (Student $student): bool => Gate::forUser($user)->allows('view-clinical-profile', $student)
        );

        if ($canSeeClinical) {
            $marks = array_merge(
                $marks,
                $this->accommodationActivatedMarks($studentIds, $from, $to),
                $this->accommodationDeactivatedMarks($studentIds, $from, $to),
                $this->barrierMarks($studentIds, $from, $to),
            );
        }

        // Calendar events are school-level (never per student), so they are
        // always present — GroupPolicy::view over the group already covers them.
        $marks = array_merge($marks, $this->calendarEventMarks($from, $to));

        return $marks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function accommodationActivatedMarks(Collection $studentIds, $from, $to): array
    {
        // Activated = created, or for a direction proposal confirmed by
        // psychopedagogy; an unconfirmed one was never activated.
        $accommodations = Accommodation::query()
            ->whereIn('student_id', $studentIds)
            ->activatedBetween($from, $to)
            ->get();

        $marks = [];

        foreach ($accommodations->groupBy(fn (Accommodation $a): string => $a->activatedAt()->toDateString()) as $date => $onDate) {
            foreach ($onDate->groupBy('type') as $type => $items) {
                $marks[] = [
                    'type' => 'accommodation_activated',
                    'date' => $date,
                    'accommodation_type' => $type,
                    'count' => $items->pluck('student_id')->unique()->count(),
                ];
            }
        }

        return $marks;
    }

    /**
     * Deactivation has no `deactivated_at` column — it is derived from the audit
     * trail (Session 3): an `updated` AuditLog on an Accommodation whose diff
     * flips `active` from true to false. Accommodations are resolved withTrashed
     * so a since-deleted one still yields its `type`.
     *
     * @return list<array<string, mixed>>
     */
    protected function accommodationDeactivatedMarks(Collection $studentIds, $from, $to): array
    {
        $accommodationsById = Accommodation::withTrashed()
            ->whereIn('student_id', $studentIds)
            ->get()
            ->keyBy('id');

        if ($accommodationsById->isEmpty()) {
            return [];
        }

        $logs = AuditLog::query()
            ->where('auditable_type', Accommodation::class)
            ->whereIn('auditable_id', $accommodationsById->keys())
            ->where('action', AuditAction::Updated)
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->get()
            ->filter(function (AuditLog $log): bool {
                $active = $log->changes['active'] ?? null;

                return is_array($active)
                    && ($active['before'] ?? null) === true
                    && ($active['after'] ?? null) === false;
            });

        $marks = [];

        foreach ($logs->groupBy(fn (AuditLog $log): string => $log->created_at->toDateString()) as $date => $onDate) {
            $byType = $onDate->groupBy(fn (AuditLog $log) => $accommodationsById[$log->auditable_id]->type);

            foreach ($byType as $type => $items) {
                $marks[] = [
                    'type' => 'accommodation_deactivated',
                    'date' => $date,
                    'accommodation_type' => $type,
                    'count' => $items
                        ->map(fn (AuditLog $log) => $accommodationsById[$log->auditable_id]->student_id)
                        ->unique()
                        ->count(),
                ];
            }
        }

        return $marks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function barrierMarks(Collection $studentIds, $from, $to): array
    {
        $barriers = Barrier::query()
            ->whereIn('student_id', $studentIds)
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->get();

        $marks = [];

        foreach ($barriers->groupBy(fn (Barrier $b): string => $b->created_at->toDateString()) as $date => $onDate) {
            $marks[] = [
                'type' => 'barrier_registered',
                'date' => $date,
                'count' => $onDate->pluck('student_id')->unique()->count(),
            ];
        }

        return $marks;
    }

    /**
     * School-level calendar events in the window (not linked to student/group
     * in the model — do not invent a link). One mark each, no aggregation.
     *
     * @return list<array<string, mixed>>
     */
    protected function calendarEventMarks($from, $to): array
    {
        return CalendarEvent::query()
            // Only the dates the whole school sees: a meeting is private to
            // its invitees (screen 21 red line), so it never becomes a mark.
            ->institutional()
            // `start_at` is stored in UTC: bound and date by the school's local
            // day, so an event at 22:00 in Montevideo stays on its own day.
            ->when($from, fn ($query) => $query->where('start_at', '>=', SchoolTime::startOfDay($from)))
            ->when($to, fn ($query) => $query->where('start_at', '<', SchoolTime::startOfDay(CarbonImmutable::parse($to)->addDay())))
            ->orderBy('start_at')
            ->get()
            ->map(fn (CalendarEvent $event): array => [
                'type' => 'calendar_event',
                'date' => CarbonImmutable::instance($event->start_at)->setTimezone(SchoolTime::timezone())->toDateString(),
                'calendar_event_id' => $event->id,
                'title' => $event->title,
            ])
            ->all();
    }
}
