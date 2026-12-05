<?php

namespace App\Actions\Groups;

use App\Models\AssessmentResult;
use App\Models\Group;
use App\Models\OfficialScaleLevel;
use App\Models\School;
use App\Models\ScreeningTestApplication;
use App\Models\ScreeningTestResult;
use App\Models\User;
use App\Services\ResultScales;
use App\Services\StudentGradeAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Screen 05 «Comparativa por año de cursada» (ClickUp 1dfd3mc4bgt): the
 * groups of one grade side by side. Strictly aggregate — every value is of the
 * whole group, never a student's (P05-DEC-02), and no student identifier is
 * returned. Groups come in name order, never ranked (P05-DEC-01).
 *
 * Nothing is computed only for this screen (P05-DEC-03): the subject averages
 * come from the loaded assessment results (numeric scores, as the group's
 * performance line), the accommodations from BuildGroupAccommodationSummary
 * (the group profile table), and the screenings from the results of each
 * screening's latest application to the group with loaded bands, counted by
 * the band names the school configured.
 */
class BuildGroupComparison
{
    public function __construct(
        protected BuildGroupAccommodationSummary $accommodations,
        protected StudentGradeAccess $gradeAccess,
        protected ResultScales $scales,
    ) {}

    /**
     * @param  Collection<int, Group>  $groups
     * @return list<array<string, mixed>>
     */
    public function __invoke(Collection $groups, User $viewer): array
    {
        return $groups
            ->sortBy('name', SORT_NATURAL)
            ->map(fn (Group $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'student_count' => $group->students()->count(),
                'subject_averages' => $this->subjectAverages($group, $viewer),
                'accommodations_by_type' => ($this->accommodations)($group, $viewer),
                'screenings' => Gate::forUser($viewer)->allows('viewAny', [ScreeningTestApplication::class, $group])
                    ? $this->screenings($group)
                    : [],
            ])
            ->values()
            ->all();
    }

    /**
     * Per subject, what the group's loaded assessment results say:
     *
     * - `average`: mean of the numeric scores (7.°CB, Bachillerato), as the
     *   group's performance line. A scale-level result (Primaria) has no
     *   score and never enters it (PA-088).
     * - `levels`: the scale-level results counted by level, with the names of
     *   the scale and in its order, every level even when nobody reached it —
     *   like a screening's bands (Eitán, 14/11, ClickUp 1dfd3mc4bgt). Empty
     *   when the subject has no level results.
     * - `school_average`: only when the school turned on «Mostrar la
     *   calificación numérica junto al nivel de avance» (PA-094) and
     *   configured its own equivalence, the mean of the level results through
     *   that equivalence. Numbers a teacher wrote next to a level are never
     *   averaged (they have no common rule). Null otherwise.
     *
     * @return list<array{subject_id: int, subject_name: string, average: float|null, results_count: int, level_results_count: int, levels: list<array{name: string, count: int}>, school_average: float|null}>
     */
    protected function subjectAverages(Group $group, User $viewer): array
    {
        $rule = $this->gradeAccess->forGroup($viewer, $group);
        $loaded = fn () => $rule->apply(AssessmentResult::query())
            ->join('assessments', 'assessments.id', '=', 'assessment_results.assessment_id')
            ->join('subjects', 'subjects.id', '=', 'assessments.subject_id')
            ->where('assessments.group_id', $group->id);

        // Level results by subject and level, read with the same visibility
        // rule as the averages.
        $levelCounts = $loaded()
            ->whereNull('assessment_results.score')
            ->whereNotNull('assessment_results.official_scale_level_id')
            ->groupBy('assessments.subject_id', 'assessment_results.official_scale_level_id')
            ->selectRaw('assessments.subject_id as subject_id, assessment_results.official_scale_level_id as level_id, count(*) as total')
            ->get()
            ->groupBy('subject_id');

        $levels = $levelCounts->isEmpty() ? collect() : $this->levelsOfScales(
            $levelCounts->collapse()->pluck('level_id')->unique()->all(),
        );
        $equivalences = $this->schoolEquivalences($group);

        return $loaded()
            ->where(fn ($loaded) => $loaded
                ->whereNotNull('assessment_results.score')
                ->orWhereNotNull('assessment_results.official_scale_level_id'))
            ->groupBy('assessments.subject_id', 'subjects.name')
            ->orderBy('subjects.name')
            ->selectRaw('assessments.subject_id as subject_id, subjects.name as subject_name, avg(assessment_results.score) as average, count(assessment_results.score) as results_count, sum(case when assessment_results.score is null then 1 else 0 end) as level_results_count')
            ->get()
            ->map(function ($row) use ($levelCounts, $levels, $equivalences): array {
                $counts = collect($levelCounts->get($row->subject_id, []))
                    ->mapWithKeys(fn ($count) => [(int) $count->level_id => (int) $count->total]);

                return [
                    'subject_id' => (int) $row->subject_id,
                    'subject_name' => (string) $row->subject_name,
                    'average' => $row->average === null ? null : round((float) $row->average, 1),
                    'results_count' => (int) $row->results_count,
                    'level_results_count' => (int) $row->level_results_count,
                    'levels' => $this->countByLevel($counts, $levels),
                    'school_average' => $this->schoolAverage($counts, $equivalences),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Every level of the scales the given levels belong to, in scale and then
     * level order.
     *
     * @param  list<int|string>  $levelIds
     * @return Collection<int, OfficialScaleLevel>
     */
    protected function levelsOfScales(array $levelIds): Collection
    {
        $scaleIds = OfficialScaleLevel::query()->whereIn('id', $levelIds)->distinct()->pluck('official_scale_id');

        return OfficialScaleLevel::query()
            ->whereIn('official_scale_id', $scaleIds)
            ->orderBy('official_scale_id')
            ->orderBy('position')
            ->get();
    }

    /**
     * The level results of one subject counted by level: every level of the
     * scales used, in order, zero included.
     *
     * @param  Collection<int, int>  $counts  level id → results
     * @param  Collection<int, OfficialScaleLevel>  $levels
     * @return list<array{name: string, count: int}>
     */
    protected function countByLevel(Collection $counts, Collection $levels): array
    {
        if ($counts->isEmpty()) {
            return [];
        }

        $scaleIds = $levels->whereIn('id', $counts->keys()->all())->pluck('official_scale_id')->unique();

        return $levels
            ->whereIn('official_scale_id', $scaleIds->all())
            ->map(fn (OfficialScaleLevel $level): array => [
                'name' => (string) $level->name,
                'count' => (int) ($counts[$level->id] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * The school's equivalence (level id → number), only when the school
     * shows the number next to the level (PA-094); empty otherwise.
     *
     * @return array<int, int>
     */
    protected function schoolEquivalences(Group $group): array
    {
        $school = School::query()->find($group->school_id);

        return $school?->show_primary_numeric_grade ? $this->scales->equivalences($school) : [];
    }

    /**
     * Mean of the level results through the school's equivalence; null when
     * there are none, or when one of their levels has no number in it.
     *
     * @param  Collection<int, int>  $counts  level id → results
     * @param  array<int, int>  $equivalences
     */
    protected function schoolAverage(Collection $counts, array $equivalences): ?float
    {
        $sum = 0;
        $total = 0;
        foreach ($counts as $levelId => $count) {
            // A level with no number in the equivalence would leave results
            // out of the mean: then there is no school average at all.
            if (! isset($equivalences[$levelId])) {
                return null;
            }
            $sum += $equivalences[$levelId] * $count;
            $total += $count;
        }

        return $total === 0 ? null : round($sum / $total, 1);
    }

    /**
     * For each screening applied to the group, its latest application with
     * banded results counted by band, in the order of the design's bands (lowest first).
     *
     * @return list<array{screening_test_type_id: int, name: string, application_date: string|null, bands: list<array{name: string, count: int}>}>
     */
    protected function screenings(Group $group): array
    {
        // The latest application with banded results wins: a new one whose
        // scores are not loaded yet must not hide the previous one. A type
        // with no banded application at all still shows (with no bands).
        return ScreeningTestApplication::query()
            ->where('group_id', $group->id)
            ->with('type')
            ->withExists(['results as has_bands' => fn ($results) => $results->whereNotNull('band')])
            ->orderByDesc('has_bands')
            ->orderByDesc('application_date')
            ->orderByDesc('id')
            ->get()
            ->unique('screening_test_type_id')
            ->map(function (ScreeningTestApplication $application): array {
                $results = ScreeningTestResult::query()
                    ->where('screening_test_application_id', $application->id)
                    ->whereNotNull('band')
                    ->with('design')
                    ->get();
                $counts = $results->countBy('band');
                $order = collect($results->first()?->design?->bandList() ?? [])->pluck('name');

                return [
                    'screening_test_type_id' => $application->screening_test_type_id,
                    'name' => (string) $application->type?->name,
                    'application_date' => $application->application_date?->toDateString(),
                    // Every band of the design, even when nobody fell in it;
                    // a band no longer in the design goes last.
                    'bands' => $order->merge($counts->keys()->diff($order))
                        ->map(fn (string $name): array => ['name' => $name, 'count' => (int) ($counts[$name] ?? 0)])
                        ->values()
                        ->all(),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }
}
