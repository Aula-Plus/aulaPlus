<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Screen 23 › Planificadores, delivery 2 (ClickUp 1dfd3mc4bgf): ANEP is
 * configured in two tabs, «ANEP · Primaria» (`anep_primary`, 1° a 6°) and
 * «ANEP · Secundaria» (`anep_secondary`, 7°CB a 3°EMS). Each starts with the
 * configuration ANEP had: names, visibility and the school's own fields.
 *
 * - Catalog: the `anep` definitions become `anep_primary` (same ids, so the
 *   schools' overrides keep pointing at them) and get a copy in
 *   `anep_secondary`, with the same keys (unit values are keyed by `key`, so
 *   they stay readable on both sides).
 * - Each school's override of an ANEP definition is copied to its Secundaria
 *   twin.
 * - Each school's own ANEP field becomes a Primaria field (same id) and gets a
 *   Secundaria copy. An own field's values are keyed `school_<id>`, so in the
 *   units of Ciclo Básico and Bachillerato groups that key is moved to the
 *   copy's id: what teachers wrote keeps showing.
 *
 * Inicial and groups without a level keep using the Primaria configuration
 * (PlannerFamily::resolvedFor), so their units are untouched.
 */
return new class extends Migration
{
    private const SECONDARY_LEVELS = ['lower_secondary', 'upper_secondary'];

    public function up(): void
    {
        $now = now();

        // 1. Catalog definitions: anep → anep_primary + a copy in anep_secondary.
        $definitions = DB::table('planner_field_definitions')->where('family', 'anep')->orderBy('id')->get();
        DB::table('planner_field_definitions')->where('family', 'anep')->update(['family' => 'anep_primary', 'updated_at' => $now]);

        $definitionTwins = [];
        foreach ($definitions as $definition) {
            $definitionTwins[$definition->id] = DB::table('planner_field_definitions')->insertGetId([
                'family' => 'anep_secondary',
                'key' => $definition->key,
                'official_name' => $definition->official_name,
                'type' => $definition->type,
                'options' => $definition->options,
                'required_by_program' => $definition->required_by_program,
                'position' => $definition->position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 2. The schools' names and visibility of those definitions.
        if ($definitionTwins !== []) {
            $overrides = DB::table('school_planner_fields')
                ->whereIn('planner_field_definition_id', array_keys($definitionTwins))
                ->orderBy('id')
                ->get();
            foreach ($overrides as $override) {
                DB::table('school_planner_fields')->insert([
                    ...$this->copyable($override),
                    'planner_field_definition_id' => $definitionTwins[$override->planner_field_definition_id],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 3. The schools' own ANEP fields, and the values of secondary units.
        $custom = DB::table('school_planner_fields')
            ->whereNull('planner_field_definition_id')
            ->where('family', 'anep')
            ->orderBy('id')
            ->get();
        DB::table('school_planner_fields')
            ->whereNull('planner_field_definition_id')
            ->where('family', 'anep')
            ->update(['family' => 'anep_primary', 'updated_at' => $now]);

        /** @var array<int, array<string, string>> $renames school id => [old key => new key] */
        $renames = [];
        foreach ($custom as $field) {
            $twinId = DB::table('school_planner_fields')->insertGetId([
                ...$this->copyable($field),
                'planner_field_definition_id' => null,
                'family' => 'anep_secondary',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $renames[$field->school_id]['school_'.$field->id] = 'school_'.$twinId;
        }

        foreach ($renames as $schoolId => $keys) {
            $this->renameUnitValues((int) $schoolId, $keys, $now);
        }
    }

    public function down(): void
    {
        $now = now();

        // The Secundaria copies go away; the Primaria configuration becomes ANEP again.
        $twins = DB::table('school_planner_fields')
            ->whereNull('planner_field_definition_id')
            ->where('family', 'anep_secondary')
            ->get();
        foreach ($twins->groupBy('school_id') as $schoolId => $fields) {
            // Best effort: back to the Primaria field with the same name and position.
            $keys = [];
            foreach ($fields as $field) {
                $original = DB::table('school_planner_fields')
                    ->where('school_id', $schoolId)
                    ->whereNull('planner_field_definition_id')
                    ->where('family', 'anep_primary')
                    ->where('name', $field->name)
                    ->where('position', $field->position)
                    ->value('id');
                if ($original !== null) {
                    $keys['school_'.$field->id] = 'school_'.$original;
                }
            }
            $this->renameUnitValues((int) $schoolId, $keys, $now);
        }
        DB::table('school_planner_fields')->whereNull('planner_field_definition_id')
            ->where('family', 'anep_secondary')->delete();
        DB::table('school_planner_fields')->whereNull('planner_field_definition_id')
            ->where('family', 'anep_primary')->update(['family' => 'anep', 'updated_at' => $now]);

        $secondary = DB::table('planner_field_definitions')->where('family', 'anep_secondary')->pluck('id');
        DB::table('school_planner_fields')->whereIn('planner_field_definition_id', $secondary)->delete();
        DB::table('planner_field_definitions')->whereIn('id', $secondary)->delete();
        DB::table('planner_field_definitions')->where('family', 'anep_primary')->update(['family' => 'anep', 'updated_at' => $now]);
    }

    /**
     * The columns a school's planner row carries over to its twin.
     *
     * @return array<string, mixed>
     */
    private function copyable(object $row): array
    {
        return [
            'school_id' => $row->school_id,
            'family' => $row->family,
            'name' => $row->name,
            'description' => $row->description,
            'purpose' => $row->purpose,
            'type' => $row->type,
            'options' => $row->options,
            'shown' => $row->shown,
            'required_by_school' => $row->required_by_school,
            'position' => $row->position,
        ];
    }

    /**
     * Moves own-field values in the units of the school's Ciclo Básico and
     * Bachillerato groups from one key to another.
     *
     * @param  array<string, string>  $keys  old key => new key
     */
    private function renameUnitValues(int $schoolId, array $keys, mixed $now): void
    {
        if ($keys === []) {
            return;
        }

        $units = DB::table('units')
            ->join('annual_plans', 'annual_plans.id', '=', 'units.annual_plan_id')
            ->join('groups', 'groups.id', '=', 'annual_plans.group_id')
            ->join('education_levels', 'education_levels.id', '=', 'groups.education_level_id')
            ->where('annual_plans.school_id', $schoolId)
            ->whereIn('education_levels.key', self::SECONDARY_LEVELS)
            ->whereNotNull('units.planner_values')
            ->select(['units.id', 'units.planner_values'])
            ->get();

        foreach ($units as $unit) {
            $values = json_decode((string) $unit->planner_values, true);
            if (! is_array($values)) {
                continue;
            }
            $changed = false;
            foreach ($keys as $old => $new) {
                if (array_key_exists($old, $values)) {
                    $values[$new] = $values[$old];
                    unset($values[$old]);
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('units')->where('id', $unit->id)->update([
                    'planner_values' => json_encode($values, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
