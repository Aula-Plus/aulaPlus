<?php

namespace App\Services;

use App\Models\Group;
use App\Models\OfficialScale;
use App\Models\School;
use App\Models\Student;
use App\Support\SchoolTime;
use Illuminate\Support\Collection;

/**
 * The «Escala de rúbrica» reading of the performance charts (PA-088, decision
 * of 04/11; ClickUp 1dfd3mc6exj): in Primaria a result is recorded as a LEVEL
 * of an official scale, and the chart's vertical axis becomes those levels,
 * with their names and in their order, never converted to a number.
 *
 * The number 1..10 only travels as data next to a level, under the same rule
 * as everywhere else (ResultScales::numericGradeFor: the school's switch, its
 * equivalence or the teacher's number), so it can never move a point.
 */
class RubricTimeline
{
    public function __construct(protected ResultScales $scales) {}

    /**
     * The scales a chart offers on its rubric axis: the ones its level
     * results were recorded with plus the Primaria scales of the groups
     * (so the filter is there before the first level is loaded). Empty for a
     * group or student outside Primaria: the chart then stays as it was.
     *
     * Each scale carries its levels in the official order (position 1 =
     * highest) and, per level, the school's own equivalence only when the
     * school shows the number next to the level.
     *
     * @param  Collection<int, int>  $usedScaleIds
     * @param  Collection<int, Group>  $groups
     * @return list<array<string, mixed>>
     */
    public function scalesPayload(School $school, Collection $usedScaleIds, Collection $groups): array
    {
        $ids = $usedScaleIds
            ->merge($groups->flatMap(fn (Group $group) => $this->scales->primaryScalesForGroup($group)->pluck('id')))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $equivalences = $school->show_primary_numeric_grade ? $this->scales->equivalences($school) : [];

        return OfficialScale::query()
            ->whereKey($ids->all())
            ->with('levels')
            ->orderBy('id')
            ->get()
            ->map(fn (OfficialScale $scale): array => [
                'id' => $scale->id,
                'name' => $scale->name,
                'levels' => $scale->levels
                    ->map(fn ($level): array => [
                        'id' => $level->id,
                        'name' => $level->name,
                        'position' => $level->position,
                        'numeric_grade' => $equivalences[$level->id] ?? null,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * The groups a student is in THIS school year, for
     * {@see self::scalesPayload()}: a student promoted from Primaria to 7.°
     * is not offered (nor opened on) the rubric axis because of last year's
     * group.
     *
     * @return Collection<int, Group>
     */
    public function groupsOf(Student $student): Collection
    {
        return $student->groups()
            ->wherePivot('school_year', SchoolTime::today()->year)
            ->with('educationLevel')
            ->get();
    }
}
