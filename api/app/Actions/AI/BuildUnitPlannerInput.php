<?php

namespace App\Actions\AI;

use App\Models\Unit;
use App\Models\User;
use App\Services\Units\UnitPlanner;
use App\Support\StudentNameMatcher;

/**
 * What the AI reads of the unit's planner for a class proposal (screen 13
 * «Unidad» › Planificación; ClickUp 1dfd3mc4bga, Eitán 2026-11-26: «que la IA
 * lea su planificador (campos completos y recursos tildados)»).
 *
 * A class that hangs from no unit reads no planner (P13-DEC-101): it answers
 * "not read" with why, and the proposal says so. A class of a unit always
 * reads it — the planner never blocks and no field is mandatory (P13-DEC-07),
 * so an empty planner is read as empty, not as missing.
 *
 * What is sent:
 * - the fields shown in the unit's planner that the teacher filled in, by
 *   the name the school gives them; a school field marked «Solo para
 *   registro» (`purpose` = `record`) is kept, never sent;
 * - «Recursos disponibles»: the names of the resources the teacher kept
 *   checked for this unit (the group's, as the plan's teacher sees them);
 * - «Diferenciación» is not repeated here: it is the group's accommodations,
 *   which already reach the AI aggregated as pedagogical actions in
 *   `accommodation_input` (CLAUDE.md rule 11 — never names nor per-student
 *   detail), so the field only points there.
 *
 * Every text is free text typed by staff and leaves for a third-party API,
 * so each one goes through {@see StudentNameMatcher} in its strict mode (any
 * name part of a student of the group, or the full name of any student of
 * the school) and the names are replaced by «…», as `StudentMarkCleaner`
 * does with materials (CLAUDE.md rule 11).
 */
class BuildUnitPlannerInput
{
    public const REASON_NO_UNIT = 'class_without_unit';

    public const DIFFERENTIATION_KEY = 'differentiation';

    public function __construct(private readonly UnitPlanner $planner) {}

    /**
     * @return array{read: bool, reason: string|null, values: array<string, mixed>|null}
     */
    public function __invoke(?Unit $unit, ?User $requester = null): array
    {
        if ($unit === null) {
            return ['read' => false, 'reason' => self::REASON_NO_UNIT, 'values' => null];
        }

        $planner = $this->planner->withValues($unit);
        $names = StudentNameMatcher::forGroup($unit->annualPlan->group);
        $fields = [];
        $differentiation = false;
        $resourcesShown = false;

        foreach ($planner['fields'] as $field) {
            if (($field['purpose'] ?? null) === 'record') {
                continue;
            }
            if ($field['key'] === UnitPlanner::RESOURCES_KEY) {
                $resourcesShown = true;

                continue;
            }
            if ($field['key'] === self::DIFFERENTIATION_KEY) {
                $differentiation = true;

                continue;
            }

            $value = $field['value'] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $fields[] = array_filter([
                'name' => $this->withoutNames($field['school_name'] ?? $field['official_name'], $names),
                'description' => $this->withoutNames($field['description'] ?? null, $names),
                'value' => $this->withoutNames($value, $names),
            ], fn ($part) => $part !== null);
        }

        $unchecked = $resourcesShown ? ($this->resourcesValue($planner['fields']) ?? []) : [];
        $resources = $resourcesShown
            ? array_values(array_map(
                fn (array $resource): string => $this->withoutNames((string) $resource['name'], $names),
                array_filter(
                    $planner['resources'],
                    fn (array $resource) => ! in_array($resource['key'], $unchecked, true)
                        && $this->requesterMaySee($resource, $unit, $requester),
                ),
            ))
            : [];

        return [
            'read' => true,
            'reason' => null,
            'values' => [
                'fields' => $fields,
                'resources' => $resources,
                'differentiation' => $differentiation ? 'accommodation_input' : null,
            ],
        ];
    }

    /**
     * The plan teacher's own resources («solo míos») are seen only by that
     * teacher (GroupAddedResourcePolicy::view): when a co-teacher of the
     * subject plans a class from a colleague's unit (P14-DEC-61), they never
     * reach the AI, so the draft cannot echo them back to the co-teacher.
     *
     * @param  array{key: string, name: string, source: string}  $resource
     */
    protected function requesterMaySee(array $resource, Unit $unit, ?User $requester): bool
    {
        return $resource['source'] !== 'own'
            || ($requester !== null && $requester->id === $unit->annualPlan->teacher_id);
    }

    protected function withoutNames(mixed $value, StudentNameMatcher $names): mixed
    {
        return $names->redactAll($value);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<string>|null
     */
    protected function resourcesValue(array $fields): ?array
    {
        foreach ($fields as $field) {
            if ($field['key'] === UnitPlanner::RESOURCES_KEY) {
                return is_array($field['value'] ?? null) ? $field['value'] : null;
            }
        }

        return null;
    }
}
