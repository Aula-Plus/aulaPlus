<?php

namespace App\Services\Indicators;

use App\Enums\CrossingOperator;
use App\Enums\IndicatorCalculation;
use App\Enums\IndicatorDisplayPlace;
use App\Enums\IndicatorSourceType;
use App\Enums\Role;
use App\Models\Crossing;
use App\Models\Group;
use App\Models\Indicator;
use App\Models\OfficialScaleLevel;
use App\Models\Student;
use App\Models\User;
use App\Services\GradeAccessRule;
use App\Services\StudentGradeAccess;
use App\Support\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where an indicator shows outside screen 30 (ClickUp 1dfd3mc4bgp, second
 * delivery): the «Cruces» tab of the student file and the group profile, each
 * as the school chose in «Dónde se ve» (IndicatorDisplayPlace).
 *
 * Who sees what is decided here, per indicator and per field, never by the
 * client (CLAUDE.md rule 11):
 *
 * - an indicator: IndicatorPolicy::viewResults — Psicopedagogía and Dirección
 *   always, a teacher only with «+ Docentes»;
 * - the crossings (readings, the badge, the group counts):
 *   CrossingPolicy::viewReadings — never a teacher.
 *
 * Red line of screen 30: nothing here lists students ordered by score. The
 * group gets counts per band and, when chosen, its points; each point carries
 * its student so whoever sees the indicator sees where each one falls on hover
 * or tap (Eitán, 04/12) — a point on a line, not a ranking. A student file
 * only gets that student's own value. Values are never logged.
 *
 * A teacher only gets an indicator whose every datum is already open to them
 * (IndicatorSourceAccess, Eitán 05/12).
 */
class IndicatorViews
{
    /** How many school years «línea en el tiempo» reaches back. */
    public const TIMELINE_YEARS = 5;

    /** A spread over fewer students would point at one of them. */
    public const MIN_PEERS = 2;

    /** @var array<int, IndicatorData> */
    protected array $years = [];

    public function __construct(protected IndicatorData $data) {}

    /**
     * @return list<string>
     */
    public static function profilePlaces(): array
    {
        return [
            IndicatorDisplayPlace::ProfileBand->value,
            IndicatorDisplayPlace::ProfileBar->value,
            IndicatorDisplayPlace::ProfileBell->value,
            IndicatorDisplayPlace::ProfileTimeline->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function groupPlaces(): array
    {
        return [IndicatorDisplayPlace::GroupBandBars->value, IndicatorDisplayPlace::GroupPoints->value];
    }

    /**
     * The indicators the user may see that show in one of the places.
     *
     * @param  list<string>  $places
     * @return Collection<int, Indicator>
     */
    public function visibleIndicators(User $user, array $places, ?GradeAccessRule $rule = null): Collection
    {
        $access = new IndicatorSourceAccess;

        return Indicator::query()->orderBy('name')->get()
            ->filter(fn (Indicator $indicator): bool => array_intersect($indicator->display_places ?? [], $places) !== []
                && $user->can('viewResults', $indicator)
                // «+ Docentes» never opens a datum closed elsewhere (R8).
                && ($rule === null || $user->hasAnyRole(Role::schoolWideValues()) || $access->teacherSeesAll($indicator, $rule)))
            ->values();
    }

    /**
     * The student file: each indicator the user may see, with the student's
     * value this school year and what each chosen display needs.
     *
     * @return list<array<string, mixed>>
     */
    public function forStudent(Student $student, User $user): array
    {
        $entry = $this->data->roster()[$student->id] ?? null;

        $rule = app(StudentGradeAccess::class)->forStudent($user, $student);

        return $this->visibleIndicators($user, self::profilePlaces(), $rule)
            ->map(fn (Indicator $indicator): array => $this->studentIndicator($indicator, $student, $entry))
            ->all();
    }

    /**
     * The group profile: counts per band and, when chosen, points without
     * names. The group's own school year is read (a past group shows how it
     * ended).
     *
     * @return list<array<string, mixed>>
     */
    public function forGroup(Group $group, User $user): array
    {
        $data = $this->dataFor((int) $group->school_year);
        $members = $this->groupMembers($group, $data);

        $rule = app(StudentGradeAccess::class)->forGroup($user, $group);
        $roster = $data->roster();

        return $this->visibleIndicators($user, self::groupPlaces(), $rule)
            ->map(function (Indicator $indicator) use ($data, $members, $roster): array {
                $places = $this->placesIn($indicator, self::groupPlaces());
                $values = array_intersect_key($data->values(IndicatorSourceType::Indicator->value, $indicator->id), $members);
                $counts = array_count_values(array_filter(array_column($values, 'band')));
                // Each point with its student, so whoever sees the indicator
                // sees where each one falls on hover or tap (Eitán, 04/12;
                // R13). Sorted by value: not a ranking, and never logged.
                $points = [];
                foreach ($values as $studentId => $datum) {
                    $points[] = [
                        'value' => (float) $datum['value'],
                        'student_id' => (int) $studentId,
                        'name' => (string) ($roster[$studentId]['name'] ?? ''),
                    ];
                }
                usort($points, static fn (array $a, array $b): int => $a['value'] <=> $b['value']);

                return [
                    'id' => $indicator->id,
                    'name' => $indicator->name,
                    'calculation' => $indicator->calculation->value,
                    'display_places' => $places,
                    'scale' => $data->scale(IndicatorSourceType::Indicator->value, $indicator->id),
                    'bands' => array_map(fn (array $band): array => [
                        ...$this->band($band),
                        'count' => (int) ($counts[$band['name']] ?? 0),
                    ], array_values($indicator->bands ?? [])),
                    'group_size' => count($members),
                    'students_with_data' => count($values),
                    'points' => in_array(IndicatorDisplayPlace::GroupPoints->value, $places, true) ? $points : null,
                ];
            })
            ->all();
    }

    /**
     * How many of the group's students each crossing reaches, and how many
     * reach at least one — counts only, no badge and no names (P30-DEC-61).
     * The caller checks CrossingPolicy::viewReadings.
     *
     * @return array{students_count: int, readings: list<array{id: int, name: string, count: int}>}
     */
    public function crossingCountsForGroup(Group $group): array
    {
        $data = $this->dataFor((int) $group->school_year);
        $members = $this->groupMembers($group, $data);
        $evaluator = new CrossingEvaluator($data);
        $reached = [];
        $readings = [];

        foreach (Crossing::query()->orderBy('name')->get() as $crossing) {
            $hits = array_intersect_key(array_flip($evaluator->matches($crossing->conditions ?? [])), $members);

            if ($hits === []) {
                continue;
            }

            $reached += $hits;
            $readings[] = ['id' => $crossing->id, 'name' => $crossing->name, 'count' => count($hits)];
        }

        return ['students_count' => count($reached), 'readings' => $readings];
    }

    /**
     * The readings that hold for the student today, each with the rule that
     * held (P04-CRU-01). The caller checks CrossingPolicy::viewReadings.
     *
     * @return list<array<string, mixed>>
     */
    public function crossingsForStudent(Student $student): array
    {
        $evaluator = new CrossingEvaluator($this->data);
        $catalog = new DataCatalog($this->data);

        return Crossing::query()->orderBy('name')->get()
            ->filter(fn (Crossing $crossing): bool => in_array($student->id, $evaluator->matches($crossing->conditions ?? []), true))
            ->map(fn (Crossing $crossing): array => [
                'id' => $crossing->id,
                'name' => $crossing->name,
                'reading' => $crossing->reading,
                'conditions' => self::presentConditions($crossing->conditions ?? [], $catalog),
            ])
            ->values()
            ->all();
    }

    /**
     * For the subtle badge in lists with names: how many crossings each
     * student reaches today (only students reaching one). The caller checks
     * CrossingPolicy::viewReadings.
     *
     * @return array<int, int> keyed by student id
     */
    public function crossingCountsPerStudent(): array
    {
        $evaluator = new CrossingEvaluator($this->data);
        $counts = [];

        foreach (Crossing::query()->get() as $crossing) {
            foreach ($evaluator->matches($crossing->conditions ?? []) as $studentId) {
                $counts[$studentId] = ($counts[$studentId] ?? 0) + 1;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * A crossing's conditions as a reading shows them: the datum's name, the
     * subject's grade rule, and the level's name for a level condition.
     *
     * @param  list<array<string, mixed>>  $conditions
     * @return list<array<string, mixed>>
     */
    public static function presentConditions(array $conditions, DataCatalog $catalog): array
    {
        $levelIds = collect($conditions)
            ->filter(fn (array $condition): bool => ($condition['operator'] ?? null) === CrossingOperator::Level->value)
            ->map(fn (array $condition): int => (int) $condition['value'])
            ->unique()->values();
        $levelNames = $levelIds->isEmpty() ? collect() : OfficialScaleLevel::query()->whereIn('id', $levelIds)->pluck('name', 'id');

        return array_values(array_map(fn (array $condition): array => [
            ...$condition,
            'source' => array_filter([
                ...$condition['source'],
                // A subject always says which grades it reads, so the
                // reading shows the rule that applied.
                'grades' => SubjectGrades::forSource((string) $condition['source']['type'], $condition['source']['grades'] ?? null),
                'name' => $catalog->name((string) $condition['source']['type'], (int) $condition['source']['id']),
            ], static fn ($value, string $key): bool => $key !== 'grades' || $value !== null, ARRAY_FILTER_USE_BOTH),
            'value_label' => ($condition['operator'] ?? null) === CrossingOperator::Level->value
                ? ($levelNames[(int) $condition['value']] ?? null)
                : null,
        ], $conditions));
    }

    /**
     * @param  array{student_id: int, name: string, group_id: int, group_name: string, school_grade_id: int|null, school_grade: string|null}|null  $entry
     * @return array<string, mixed>
     */
    protected function studentIndicator(Indicator $indicator, Student $student, ?array $entry): array
    {
        $type = IndicatorSourceType::Indicator->value;
        $places = $this->placesIn($indicator, self::profilePlaces());
        $values = $this->data->values($type, $indicator->id);
        $own = $values[$student->id] ?? null;
        $band = $own === null ? null : Indicator::bandIn($indicator->bands ?? [], (float) $own['value']);

        return [
            'id' => $indicator->id,
            'name' => $indicator->name,
            'calculation' => $indicator->calculation->value,
            'display_places' => $places,
            'school_year' => $this->data->schoolYear(),
            'value' => $own === null ? null : (float) $own['value'],
            'band' => $band === null ? null : $this->band(array_values($indicator->bands ?? [])[$band['index']]),
            'bands' => array_map(fn (array $band): array => $this->band($band), array_values($indicator->bands ?? [])),
            'scale' => $this->data->scale($type, $indicator->id),
            'population' => $own['population'] ?? null,
            'group_range' => in_array(IndicatorDisplayPlace::ProfileBar->value, $places, true) && $own !== null && $entry !== null
                ? $this->groupRange($values, $entry)
                : null,
            'bell' => in_array(IndicatorDisplayPlace::ProfileBell->value, $places, true) && $own !== null && $entry !== null
                ? $this->bell($indicator, $values, $own, $entry)
                : null,
            'timeline' => in_array(IndicatorDisplayPlace::ProfileTimeline->value, $places, true)
                ? $this->timeline($indicator, $student)
                : null,
        ];
    }

    /**
     * «Barra dentro del grupo»: where the group's values go, from lowest to
     * highest — the range, never anybody else's position.
     *
     * @param  array<int, array<string, mixed>>  $values
     * @param  array{group_id: int, group_name: string}  $entry
     * @return array{min: float, max: float, size: int, group_name: string}|null
     */
    protected function groupRange(array $values, array $entry): ?array
    {
        $roster = $this->data->roster();
        $peers = [];

        foreach ($values as $studentId => $datum) {
            if (($roster[$studentId]['group_id'] ?? null) === $entry['group_id']) {
                $peers[] = (float) $datum['value'];
            }
        }

        if (count($peers) < self::MIN_PEERS) {
            return null;
        }

        return ['min' => min($peers), 'max' => max($peers), 'size' => count($peers), 'group_name' => $entry['group_name']];
    }

    /**
     * «Campana»: the normal curve of the student's population. A Z score is
     * already measured in it (mean 0, deviation 1, its own population); any
     * other indicator uses the same grade and year (the group when it has no
     * grade), like the Z score's default.
     *
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<string, mixed>  $own
     * @param  array{group_id: int, group_name: string, school_grade_id: int|null, school_grade: string|null}  $entry
     * @return array{mean: float, sd: float, population: array{kind: string, label: string|null, size: int}}|null
     */
    protected function bell(Indicator $indicator, array $values, array $own, array $entry): ?array
    {
        if ($indicator->calculation === IndicatorCalculation::ZScore) {
            return $own['population'] === null ? null : ['mean' => 0.0, 'sd' => 1.0, 'population' => $own['population']];
        }

        $roster = $this->data->roster();
        $byGrade = $entry['school_grade_id'] !== null;
        $peers = [];

        foreach ($values as $studentId => $datum) {
            $student = $roster[$studentId] ?? null;

            if ($student !== null && ($byGrade
                ? $student['school_grade_id'] === $entry['school_grade_id']
                : $student['group_id'] === $entry['group_id'])) {
                $peers[] = (float) $datum['value'];
            }
        }

        $size = count($peers);

        if ($size < self::MIN_PEERS) {
            return null;
        }

        $mean = array_sum($peers) / $size;
        $sd = sqrt(array_sum(array_map(static fn (float $x): float => ($x - $mean) ** 2, $peers)) / $size);

        if ($sd == 0.0) {
            return null;
        }

        return [
            'mean' => round($mean, 2),
            'sd' => round($sd, 2),
            'population' => $byGrade
                ? ['kind' => 'grade_year', 'label' => $entry['school_grade'], 'size' => $size]
                : ['kind' => 'group', 'label' => $entry['group_name'], 'size' => $size],
        ];
    }

    /**
     * «Línea en el tiempo»: the student's value in each school year they had
     * a group (the last few), each year read with its own data.
     *
     * @return list<array{year: int, value: float, band: string|null, band_color: string|null}>
     */
    protected function timeline(Indicator $indicator, Student $student): array
    {
        $years = DB::table('group_student')
            ->join('groups', 'groups.id', '=', 'group_student.group_id')
            ->where('groups.school_id', Tenancy::schoolId())
            ->where('group_student.student_id', $student->id)
            ->where('group_student.school_year', '<=', $this->data->schoolYear())
            ->distinct()
            ->orderByDesc('group_student.school_year')
            ->limit(self::TIMELINE_YEARS)
            ->pluck('group_student.school_year')
            ->map(static fn ($year): int => (int) $year)
            ->sort()
            ->values();

        $points = [];

        foreach ($years as $year) {
            $datum = $this->dataFor($year)->values(IndicatorSourceType::Indicator->value, $indicator->id)[$student->id] ?? null;

            if ($datum === null) {
                continue;
            }

            $points[] = [
                'year' => $year,
                'value' => (float) $datum['value'],
                'band' => $datum['band'],
                'band_color' => Indicator::bandIn($indicator->bands ?? [], (float) $datum['value'])['color'] ?? null,
            ];
        }

        return $points;
    }

    /**
     * The group's students in its school year, keyed by id (roster members only).
     *
     * @return array<int, true>
     */
    protected function groupMembers(Group $group, IndicatorData $data): array
    {
        $ids = DB::table('group_student')
            ->where('group_id', $group->id)
            ->where('school_year', $group->school_year)
            ->pluck('student_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return array_intersect_key(array_fill_keys($ids, true), $data->roster());
    }

    protected function dataFor(int $year): IndicatorData
    {
        return $this->years[$year] ??= $this->data->forYear($year);
    }

    /**
     * The indicator's chosen places among the given ones, in the given order.
     *
     * @param  list<string>  $places
     * @return list<string>
     */
    protected function placesIn(Indicator $indicator, array $places): array
    {
        return array_values(array_intersect($places, $indicator->display_places ?? []));
    }

    /**
     * @param  array<string, mixed>  $band
     * @return array{name: string, color: string, max: float|null, meaning: string}
     */
    protected function band(array $band): array
    {
        return [
            'name' => (string) $band['name'],
            'color' => (string) $band['color'],
            'max' => isset($band['max']) ? (float) $band['max'] : null,
            'meaning' => (string) ($band['meaning'] ?? ''),
        ];
    }
}
