<?php

use App\Enums\PlannerFamily;
use App\Models\AnnualPlan;
use App\Models\CurricularFramework;
use App\Models\Group;
use App\Models\PlannerFieldDefinition;
use App\Models\School;
use App\Models\SchoolPlannerField;
use App\Models\Subject;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// ClickUp 1dfd3mc4bgf, delivery 2 — Planificadores: «ANEP · Primaria» (1° a
// 6°) and «ANEP · Secundaria» (7°CB a 3°EMS), each applied only to the units
// of the group-subjects of its level.

/**
 * A school with ANEP as mandatory regime for every level and one group per
 * level (plus one without a level), all teaching the same subject.
 *
 * @return array{school: School, director: User, teacher: User, subject: Subject, groups: array<string, Group>}
 */
function anepSplitScenario(): array
{
    $school = School::factory()->create();
    $director = User::factory()->forSchool($school)->director()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);

    // Global catalog: shared by every school of the test.
    $ebi = CurricularFramework::query()->where('name', 'ANEP EBI')->first()
        ?? CurricularFramework::factory()->anep()->create(['name' => 'ANEP EBI', 'education_levels' => ['initial', 'primary', 'lower_secondary']]);
    $ems = CurricularFramework::query()->where('name', 'ANEP Bachillerato')->first()
        ?? CurricularFramework::factory()->anep()->create(['name' => 'ANEP Bachillerato', 'education_levels' => ['upper_secondary']]);
    $school->curricularFrameworks()->attach([
        $ebi->id => ['active' => true, 'mandatory' => true],
        $ems->id => ['active' => true, 'mandatory' => true],
    ]);

    $groups = [];
    foreach (['initial', 'primary', 'lower_secondary', 'upper_secondary', 'none'] as $level) {
        $factory = Group::factory();
        $groups[$level] = ($level === 'none' ? $factory : $factory->atLevel($level))
            ->create(['school_id' => $school->id, 'name' => "Grupo {$level}"]);
        $groups[$level]->teachers()->attach($teacher, ['subject_id' => $subject->id]);
    }

    return ['school' => $school, 'director' => $director, 'teacher' => $teacher, 'subject' => $subject, 'groups' => $groups];
}

function anepDefinition(PlannerFamily $family): PlannerFieldDefinition
{
    return PlannerFieldDefinition::query()
        ->where('family', $family->value)
        ->where('key', 'mcn_priority_competencies')
        ->firstOrFail();
}

/** @return Collection<string, array<string, mixed>> */
function anepPlannerOf(Group $group, Subject $subject)
{
    return collect(test()->getJson("/api/v1/groups/{$group->id}/subjects/{$subject->id}/planner-fields")
        ->assertOk()->json('data.fields'));
}

it('shows «ANEP · Primaria» and «ANEP · Secundaria», each with the ANEP fields, and no bare ANEP tab', function () {
    $s = anepSplitScenario();
    Sanctum::actingAs($s['director']);

    $data = collect($this->getJson('/api/v1/planner-settings')->assertOk()->json('data'))->keyBy('family');

    expect($data->keys()->all())->toBe(['common', 'anep_primary', 'anep_secondary', 'ib_myp', 'ib_pyp', 'cambridge', 'igcse', 'ib_dp']);
    foreach (['anep_primary', 'anep_secondary'] as $family) {
        expect(collect($data[$family]['fields'])->pluck('key')->all())->toBe(['mcn_priority_competencies'])
            ->and($data[$family]['fields'][0]['official_name'])->toBe('Competencias del MCN priorizadas en el año')
            ->and($data[$family]['fields'][0]['required_by_program'])->toBeTrue()
            ->and($data[$family]['fields'][0]['family'])->toBe($family);
    }
    expect(PlannerFieldDefinition::query()->where('family', 'anep')->exists())->toBeFalse();
});

it('applies Primaria to 1° a 6° (and Inicial / no level) and Secundaria to Ciclo Básico and Bachillerato', function () {
    $s = anepSplitScenario();
    Sanctum::actingAs($s['director']);

    $this->putJson('/api/v1/planner-settings/fields/'.anepDefinition(PlannerFamily::AnepPrimary)->id, [
        'school_name' => 'Competencias (escuela)', 'shown' => true,
    ])->assertOk();
    $this->putJson('/api/v1/planner-settings/fields/'.anepDefinition(PlannerFamily::AnepSecondary)->id, [
        'school_name' => 'Competencias (liceo)', 'shown' => true,
    ])->assertOk();
    $this->postJson('/api/v1/planner-settings/custom-fields', [
        'name' => 'Proyecto de centro', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_secondary',
    ])->assertCreated();
    $this->postJson('/api/v1/planner-settings/custom-fields', [
        'name' => 'Lectura diaria', 'type' => 'short_text', 'purpose' => 'record', 'family' => 'anep_primary',
    ])->assertCreated();

    Sanctum::actingAs($s['teacher']);
    $expected = [
        'primary' => ['Competencias (escuela)', 'Lectura diaria', 'anep_primary'],
        'initial' => ['Competencias (escuela)', 'Lectura diaria', 'anep_primary'],
        'none' => ['Competencias (escuela)', 'Lectura diaria', 'anep_primary'],
        'lower_secondary' => ['Competencias (liceo)', 'Proyecto de centro', 'anep_secondary'],
        'upper_secondary' => ['Competencias (liceo)', 'Proyecto de centro', 'anep_secondary'],
    ];
    foreach ($expected as $level => [$competencies, $own, $family]) {
        $fields = anepPlannerOf($s['groups'][$level], $s['subject']);
        $names = $fields->pluck('school_name')->filter()->values()->all();
        $other = $family === 'anep_primary' ? ['Competencias (liceo)', 'Proyecto de centro'] : ['Competencias (escuela)', 'Lectura diaria'];

        expect($names)->toContain($competencies, $own)->not->toContain(...$other);
        expect($fields->firstWhere('key', 'mcn_priority_competencies')['family'])->toBe($family);
        // One ANEP field, never both tabs.
        expect($fields->where('key', 'mcn_priority_competencies'))->toHaveCount(1);
    }
});

it('keeps unit values readable in both families: they are keyed by field key, not by family', function () {
    $s = anepSplitScenario();
    $units = [];
    foreach (['primary', 'upper_secondary'] as $level) {
        $plan = AnnualPlan::factory()->create([
            'school_id' => $s['school']->id, 'group_id' => $s['groups'][$level]->id,
            'subject_id' => $s['subject']->id, 'teacher_id' => $s['teacher']->id,
        ]);
        $units[$level] = Unit::factory()->create([
            'annual_plan_id' => $plan->id,
            'planner_values' => ['mcn_priority_competencies' => ['Comunicación']],
        ]);
    }
    Sanctum::actingAs($s['teacher']);

    foreach ($units as $level => $unit) {
        $field = collect($this->getJson("/api/v1/units/{$unit->id}")->assertOk()->json('data.planner.fields'))
            ->firstWhere('key', 'mcn_priority_competencies');
        expect($field['value'])->toBe(['Comunicación'])
            ->and($field['family'])->toBe($level === 'primary' ? 'anep_primary' : 'anep_secondary');
    }
});

it('renames but never hides an ANEP field in either tab', function () {
    $s = anepSplitScenario();
    Sanctum::actingAs($s['director']);

    foreach ([PlannerFamily::AnepPrimary, PlannerFamily::AnepSecondary] as $family) {
        $this->putJson('/api/v1/planner-settings/fields/'.anepDefinition($family)->id, ['school_name' => 'X', 'shown' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('shown');
    }
    expect(SchoolPlannerField::withoutGlobalScopes()->count())->toBe(0);
});

it('rejects an unknown family or the framework-level anep for a school field', function (mixed $family) {
    $s = anepSplitScenario();
    Sanctum::actingAs($s['director']);

    $this->postJson('/api/v1/planner-settings/custom-fields', [
        'name' => 'X', 'type' => 'short_text', 'purpose' => 'ai', 'family' => $family,
    ])->assertUnprocessable()->assertJsonValidationErrors('family');

    expect(SchoolPlannerField::withoutGlobalScopes()->count())->toBe(0);
})->with(['anep', 'anep_inicial', 'primaria', 42]);

it('forbids teachers and psychopedagogy to configure the ANEP tabs', function () {
    $s = anepSplitScenario();
    $psychopedagogue = User::factory()->forSchool($s['school'])->psychopedagogue()->create();
    $field = Tenancy::forSchool($s['school'], fn () => SchoolPlannerField::query()->create([
        'name' => 'Proyecto de centro', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_secondary', 'position' => 1,
    ]));

    foreach ([$s['teacher'], $psychopedagogue] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/planner-settings')->assertForbidden();
        $this->putJson('/api/v1/planner-settings/fields/'.anepDefinition(PlannerFamily::AnepSecondary)->id, [
            'school_name' => 'Otro', 'shown' => true,
        ])->assertForbidden();
        $this->postJson('/api/v1/planner-settings/custom-fields', [
            'name' => 'X', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_primary',
        ])->assertForbidden();
        $this->putJson("/api/v1/planner-settings/custom-fields/{$field->id}", [
            'name' => 'Otro', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_primary',
        ])->assertForbidden();
        $this->deleteJson("/api/v1/planner-settings/custom-fields/{$field->id}")->assertForbidden();
    }

    expect(SchoolPlannerField::withoutGlobalScopes()->count())->toBe(1)
        ->and(SchoolPlannerField::withoutGlobalScopes()->value('family'))->toBe(PlannerFamily::AnepSecondary);
});

it('keeps each school ANEP configuration to itself', function () {
    $s = anepSplitScenario();
    $other = anepSplitScenario();
    $foreign = Tenancy::forSchool($other['school'], fn () => SchoolPlannerField::query()->create([
        'name' => 'Ajeno', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_secondary', 'position' => 1,
    ]));
    Sanctum::actingAs($other['director']);
    $this->putJson('/api/v1/planner-settings/fields/'.anepDefinition(PlannerFamily::AnepSecondary)->id, [
        'school_name' => 'Del otro colegio', 'shown' => true,
    ])->assertOk();

    Sanctum::actingAs($s['director']);
    $this->putJson("/api/v1/planner-settings/custom-fields/{$foreign->id}", [
        'name' => 'Mío', 'type' => 'short_text', 'purpose' => 'ai', 'family' => 'anep_secondary',
    ])->assertNotFound();
    $this->deleteJson("/api/v1/planner-settings/custom-fields/{$foreign->id}")->assertNotFound();
    // Another school's group-subject planner does not exist for this one.
    $this->getJson("/api/v1/groups/{$other['groups']['lower_secondary']->id}/subjects/{$other['subject']->id}/planner-fields")
        ->assertNotFound();

    $secondary = collect($this->getJson('/api/v1/planner-settings')->json('data'))->firstWhere('family', 'anep_secondary');
    expect($secondary['fields'][0]['school_name'])->toBeNull()
        ->and($secondary['custom_fields'])->toBe([]);
    expect(SchoolPlannerField::withoutGlobalScopes()->whereKey($foreign->id)->value('name'))->toBe('Ajeno');
});

it('copies every school ANEP configuration into both tabs when migrating', function () {
    $s = anepSplitScenario();
    $migration = require database_path('migrations/2026_12_01_000001_split_anep_planner_family.php');
    // Back to the state before the split: a single ANEP family.
    $migration->down();
    expect(DB::table('planner_field_definitions')->where('family', 'anep')->count())->toBe(1);
    $definitionId = DB::table('planner_field_definitions')->where('family', 'anep')->value('id');

    $now = now();
    DB::table('school_planner_fields')->insert([
        'school_id' => $s['school']->id, 'planner_field_definition_id' => $definitionId,
        'name' => 'Competencias priorizadas', 'shown' => true, 'position' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $ownId = DB::table('school_planner_fields')->insertGetId([
        'school_id' => $s['school']->id, 'planner_field_definition_id' => null, 'family' => 'anep',
        'name' => 'Proyecto de centro', 'description' => 'El proyecto del año', 'purpose' => 'record',
        'type' => 'short_text', 'shown' => true, 'required_by_school' => true, 'position' => 3,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $commonOwnId = DB::table('school_planner_fields')->insertGetId([
        'school_id' => $s['school']->id, 'planner_field_definition_id' => null, 'family' => null,
        'name' => 'Hilo conductor', 'purpose' => 'ai', 'type' => 'short_text', 'shown' => true, 'position' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $values = ['school_'.$ownId => 'Huerta', 'school_'.$commonOwnId => 'Agua', 'contents' => 'Fracciones'];
    $units = [];
    foreach (['primary', 'lower_secondary', 'initial'] as $level) {
        $plan = AnnualPlan::factory()->create([
            'school_id' => $s['school']->id, 'group_id' => $s['groups'][$level]->id,
            'subject_id' => $s['subject']->id, 'teacher_id' => $s['teacher']->id,
        ]);
        $units[$level] = Unit::factory()->create(['annual_plan_id' => $plan->id, 'planner_values' => $values]);
    }

    $migration->up();

    // Catalog: same keys in both families, none left in `anep`.
    expect(DB::table('planner_field_definitions')->where('family', 'anep')->count())->toBe(0)
        ->and(DB::table('planner_field_definitions')->where('family', 'anep_primary')->pluck('key')->all())->toBe(['mcn_priority_competencies'])
        ->and(DB::table('planner_field_definitions')->where('family', 'anep_secondary')->pluck('key')->all())->toBe(['mcn_priority_competencies']);
    expect(DB::table('planner_field_definitions')->where('id', $definitionId)->value('family'))->toBe('anep_primary');

    // Overrides and own fields: one per tab, same content.
    $own = DB::table('school_planner_fields')->whereNull('planner_field_definition_id')->where('name', 'Proyecto de centro')->get()->keyBy('family');
    expect($own->keys()->sort()->values()->all())->toBe(['anep_primary', 'anep_secondary'])
        ->and($own['anep_primary']->id)->toBe($ownId)
        ->and($own['anep_secondary']->description)->toBe('El proyecto del año')
        ->and($own['anep_secondary']->purpose)->toBe('record')
        ->and((bool) $own['anep_secondary']->required_by_school)->toBeTrue();
    expect(DB::table('school_planner_fields')->whereNotNull('planner_field_definition_id')->pluck('name')->all())
        ->toBe(['Competencias priorizadas', 'Competencias priorizadas']);
    expect(DB::table('school_planner_fields')->where('name', 'Hilo conductor')->count())->toBe(1);

    // Settings and unit planners read the copied configuration.
    Sanctum::actingAs($s['director']);
    $settings = collect($this->getJson('/api/v1/planner-settings')->json('data'))->keyBy('family');
    foreach (['anep_primary', 'anep_secondary'] as $family) {
        expect($settings[$family]['fields'][0]['school_name'])->toBe('Competencias priorizadas')
            ->and($settings[$family]['custom_fields'][0]['school_name'])->toBe('Proyecto de centro');
    }

    // What teachers wrote keeps showing: secondary units moved to the copy's key.
    $secondaryKey = 'school_'.$own['anep_secondary']->id;
    expect(Unit::query()->find($units['lower_secondary']->id)->planner_values)
        ->toBe(['school_'.$commonOwnId => 'Agua', 'contents' => 'Fracciones', $secondaryKey => 'Huerta']);
    expect(Unit::query()->find($units['primary']->id)->planner_values)->toBe($values)
        ->and(Unit::query()->find($units['initial']->id)->planner_values)->toBe($values);

    Sanctum::actingAs($s['teacher']);
    foreach (['primary' => 'school_'.$ownId, 'lower_secondary' => $secondaryKey] as $level => $key) {
        $field = collect($this->getJson("/api/v1/units/{$units[$level]->id}")->assertOk()->json('data.planner.fields'))
            ->firstWhere('key', $key);
        expect($field['school_name'])->toBe('Proyecto de centro')->and($field['value'])->toBe('Huerta');
    }
});
