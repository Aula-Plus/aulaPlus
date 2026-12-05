<?php

namespace App\Services\Indicators;

use App\Enums\GradesVisibility;
use App\Enums\IndicatorSourceType;
use App\Models\Indicator;
use App\Models\School;
use App\Models\ScreeningTestType;
use App\Models\Subject;
use App\Services\GradeAccessRule;
use App\Support\Tenancy;

/**
 * «+ Docentes» never opens by itself a datum that is closed to teachers
 * elsewhere (Eitán, 05/12, ClickUp 1dfd3mc4bgp, answer 1A; CLAUDE.md rule 11).
 * An indicator reaches a teacher only when every datum it comes from (through
 * other indicators too) is already open to that teacher:
 *
 * - a screening: its type has «lo ven los docentes» on;
 * - a subject's grades: the teacher teaches that subject to the student (or
 *   in the group), or the school shows every subject live
 *   (StudentGradeAccess). «Hasta el último corte» is not enough: the
 *   indicator reads today's grades;
 * - a datum loaded from outside: no other setting closes it to teachers, so
 *   «+ Docentes» decides (assumption recorded in the PR).
 *
 * If someone closes the datum again, the indicator stops showing: this is
 * checked on every read, never stored.
 */
class IndicatorSourceAccess
{
    /** Indicators can be built from indicators; this bounds a bad cycle. */
    protected const MAX_DEPTH = 5;

    /** @var array<int, bool> */
    protected array $screeningOpen = [];

    /** @var array<int, Indicator|null> */
    protected array $indicators = [];

    /**
     * Whether a teacher with this grade rule sees every datum of the indicator.
     */
    public function teacherSeesAll(Indicator $indicator, GradeAccessRule $rule): bool
    {
        foreach ($this->leaves($indicator->inputs ?? []) as $input) {
            $open = match ($input['type']) {
                IndicatorSourceType::Screening->value => $this->screeningOpen($input['id']),
                IndicatorSourceType::Subject->value => ! $rule->restricted || in_array($input['id'], $rule->ownSubjectIds, true),
                IndicatorSourceType::External->value => true,
                default => false,
            };

            if (! $open) {
                return false;
            }
        }

        return true;
    }

    /**
     * What is closed to teachers in general, for the warning shown when «+
     * Docentes» is turned on (R9): which datum, why, and where it opens. A
     * subject's grades are closed only to the teachers who don't teach it.
     *
     * @param  list<array<string, mixed>>  $inputs
     * @return list<array{type: string, id: int, name: string, reason: string}>
     */
    public function closedForTeachers(array $inputs): array
    {
        $closed = [];
        $gradesHidden = null;

        foreach ($this->leaves($inputs) as $input) {
            $key = $input['type'].':'.$input['id'];
            if (isset($closed[$key])) {
                continue;
            }

            if ($input['type'] === IndicatorSourceType::Screening->value && ! $this->screeningOpen($input['id'])) {
                $closed[$key] = [
                    'type' => $input['type'],
                    'id' => $input['id'],
                    'name' => (string) ScreeningTestType::query()->whereKey($input['id'])->value('name'),
                    'reason' => 'screening_hidden',
                ];
            }

            if ($input['type'] === IndicatorSourceType::Subject->value) {
                $gradesHidden ??= $this->gradesHiddenToOtherTeachers();
                if ($gradesHidden) {
                    $closed[$key] = [
                        'type' => $input['type'],
                        'id' => $input['id'],
                        'name' => (string) Subject::query()->whereKey($input['id'])->value('name'),
                        'reason' => 'grades_hidden',
                    ];
                }
            }
        }

        return array_values($closed);
    }

    /**
     * The non-indicator data an indicator comes from, following indicators.
     *
     * @param  list<array<string, mixed>>  $inputs
     * @return list<array{type: string, id: int}>
     */
    protected function leaves(array $inputs, int $depth = 0): array
    {
        $leaves = [];

        foreach ($inputs as $input) {
            $type = (string) ($input['type'] ?? '');
            $id = (int) ($input['id'] ?? 0);

            if ($type !== IndicatorSourceType::Indicator->value) {
                $leaves[] = ['type' => $type, 'id' => $id];

                continue;
            }

            $inner = $this->indicator($id);
            if ($inner === null || $depth >= self::MAX_DEPTH) {
                // Unknown or too deep: treat as closed rather than open.
                $leaves[] = ['type' => 'unknown', 'id' => $id];

                continue;
            }

            array_push($leaves, ...$this->leaves($inner->inputs ?? [], $depth + 1));
        }

        return $leaves;
    }

    protected function screeningOpen(int $id): bool
    {
        return $this->screeningOpen[$id] ??= (bool) ScreeningTestType::query()->whereKey($id)->value('teacher_visible');
    }

    protected function indicator(int $id): ?Indicator
    {
        if (! array_key_exists($id, $this->indicators)) {
            $this->indicators[$id] = Indicator::query()->find($id);
        }

        return $this->indicators[$id];
    }

    protected function gradesHiddenToOtherTeachers(): bool
    {
        $school = School::query()->find(Tenancy::schoolId());

        return $school === null || $school->grades_visibility !== GradesVisibility::AllLive;
    }
}
