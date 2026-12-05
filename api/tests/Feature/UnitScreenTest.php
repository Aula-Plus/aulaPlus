<?php

use App\Actions\AI\BuildProposalContext;
use App\Actions\AI\BuildUnitPlannerInput;
use App\Enums\AIProposalType;
use App\Enums\CurricularItemType;
use App\Jobs\GenerateAIProposalJob;
use App\Models\Accommodation;
use App\Models\AIProposal;
use App\Models\AnnualPlan;
use App\Models\CurricularCatalog;
use App\Models\CurricularFramework;
use App\Models\CurricularItem;
use App\Models\Group;
use App\Models\GroupWriteWindow;
use App\Models\School;
use App\Models\SchoolPlannerField;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Unit;
use App\Models\UnitObjective;
use App\Models\User;
use App\Services\SchoolYears\SchoolYearCalendar;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * Screen 13 — Unidad (ClickUp 1dfd3mc4bga): the teacher fills the unit
 * planner (no field is mandatory), links objectives to curricular items of
 * the program catalog, and opens «A mano»; Psicopedagogía and Dirección read.
 */
function unitScreenSetup(): array
{
    $school = School::factory()->create();
    $framework = CurricularFramework::factory()->create();
    $school->curricularFrameworks()->attach($framework, ['active' => true]);
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $subject = leadGroup($group, $teacher);
    $plan = AnnualPlan::factory()->create([
        'group_id' => $group->id,
        'subject_id' => $subject->id,
        'teacher_id' => $teacher->id,
        'curricular_framework_id' => $framework->id,
        'year' => 2026,
    ]);
    $unit = Unit::factory()->create(['annual_plan_id' => $plan->id, 'name' => 'Ecuaciones', 'position' => 1]);
    $objective = new UnitObjective;
    $objective->forceFill([
        'school_id' => $school->id,
        'unit_id' => $unit->id,
        'description' => 'Traducir un enunciado a lenguaje algebraico',
        'position' => 1,
    ])->save();

    return [$school, $framework, $teacher, $group, $subject, $unit, $objective];
}

it('shows the unit with its objectives and planner to its teacher', function () {
    [, , $teacher, , , $unit, $objective] = unitScreenSetup();
    Sanctum::actingAs($teacher);

    $response = $this->getJson("/api/v1/units/{$unit->id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Ecuaciones')
        ->assertJsonPath('data.can_edit', true)
        ->assertJsonPath('data.objectives.0.id', $objective->id)
        ->assertJsonPath('data.objectives.0.curricular_items', []);

    $keys = collect($response->json('data.planner.fields'))->pluck('key');
    expect($keys)->toContain('contents', 'problem_question', 'differentiation');
});

it('lets psychopedagogy and direction read the unit but not edit it', function () {
    [$school, , , , , $unit] = unitScreenSetup();

    foreach ([User::factory()->forSchool($school)->psychopedagogue()->create(), User::factory()->forSchool($school)->director()->create()] as $reader) {
        Sanctum::actingAs($reader);
        $this->getJson("/api/v1/units/{$unit->id}")->assertOk()->assertJsonPath('data.can_edit', false);
        $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['contents' => 'x']])->assertForbidden();
    }
});

it('hides another teacher\'s unit and another school\'s unit', function () {
    [$school, , , , , $unit] = unitScreenSetup();

    Sanctum::actingAs(User::factory()->forSchool($school)->teacher()->create());
    $this->getJson("/api/v1/units/{$unit->id}")->assertForbidden();

    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->director()->create());
    $this->getJson("/api/v1/units/{$unit->id}")->assertNotFound();
});

it('saves planner values without making any field mandatory', function () {
    [, , $teacher, , , $unit] = unitScreenSetup();
    Sanctum::actingAs($teacher);

    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => [
        'duration_hours' => 12,
        'problem_question' => '¿Cómo sé que mi resultado es correcto?',
        'planned_assessment' => 'Escrito',
    ]])->assertOk();

    expect($unit->refresh()->planner_values)->toMatchArray([
        'duration_hours' => 12,
        'problem_question' => '¿Cómo sé que mi resultado es correcto?',
        'planned_assessment' => 'Escrito',
    ]);

    // Clearing one keeps the others.
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['duration_hours' => null]])
        ->assertOk();
    expect($unit->refresh()->planner_values)->not->toHaveKey('duration_hours')
        ->and($unit->planner_values)->toHaveKey('problem_question');

    $field = collect($this->getJson("/api/v1/units/{$unit->id}")->json('data.planner.fields'))->firstWhere('key', 'planned_assessment');
    expect($field['value'])->toBe('Escrito');
});

it('rejects planner values that do not fit their field', function () {
    [, , $teacher, , , $unit] = unitScreenSetup();
    Sanctum::actingAs($teacher);

    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => [
        'planned_assessment' => 'Cualquier cosa',
        'differentiation' => 'Escrito a mano',
        'key_concept' => 'Sistemas',
        'duration_hours' => 'doce',
    ]])->assertUnprocessable()
        ->assertJsonValidationErrors([
            'values.planned_assessment',
            // Automatic: filled by Aula+.
            'values.differentiation',
            // An IB MYP field is not part of a planner whose program is not MYP.
            'values.key_concept',
            'values.duration_hours',
        ]);
});

/**
 * «Recursos disponibles» in the unit (answer of 2026-11-21, PA-118): the
 * group's list as the plan's teacher sees it, and the teacher unchecks what
 * they do not use in this unit.
 */
it('lists the group resources as the plan teacher sees them and stores the ones unchecked for the unit', function () {
    [$school, , $teacher, $group, , $unit] = unitScreenSetup();
    $director = User::factory()->forSchool($school)->director()->create();
    $colleague = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($group, $colleague);

    Sanctum::actingAs($director);
    $garden = $this->postJson('/api/v1/school-resources', ['name' => 'Huerta escolar'])->json('data.id');
    $lab = $this->postJson('/api/v1/school-resources', ['name' => 'Laboratorio'])->json('data.id');
    $this->putJson("/api/v1/groups/{$group->id}/resources/school/{$lab}", ['available' => false])->assertOk();

    Sanctum::actingAs($teacher);
    $tv = $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Tele', 'visibility' => 'group'])
        ->assertCreated()->json('data.group.0.id');
    $own = $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Calculadoras', 'visibility' => 'own'])
        ->json('data.group.1.id');
    Sanctum::actingAs($colleague);
    $colleagueOwn = $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Parlante', 'visibility' => 'own'])
        ->assertCreated()->json('data.group.1.id');

    // The school's resource the group unchecked and the colleague's own are not listed.
    $expected = [
        ['key' => "school:{$garden}", 'name' => 'Huerta escolar', 'source' => 'school'],
        ['key' => "group:{$tv}", 'name' => 'Tele', 'source' => 'group'],
        ['key' => "group:{$own}", 'name' => 'Calculadoras', 'source' => 'own'],
    ];
    Sanctum::actingAs($teacher);
    $this->getJson("/api/v1/units/{$unit->id}")->assertOk()->assertJsonPath('data.planner.resources', $expected);
    // Dirección and Psicopedagogía read the same list, from the plan teacher's view.
    foreach ([$director, User::factory()->forSchool($school)->psychopedagogue()->create()] as $reader) {
        Sanctum::actingAs($reader);
        $this->getJson("/api/v1/units/{$unit->id}")->assertJsonPath('data.planner.resources', $expected);
    }

    Sanctum::actingAs($teacher);
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['resources' => ["school:{$garden}"]]])
        ->assertOk()
        ->assertJsonPath('data.resources.0.key', "school:{$garden}");
    expect($unit->refresh()->planner_values)->toMatchArray(['resources' => ["school:{$garden}"]]);
    $field = collect($this->getJson("/api/v1/units/{$unit->id}")->json('data.planner.fields'))->firstWhere('key', 'resources');
    expect($field['value'])->toBe(["school:{$garden}"]);

    // Only keys of the listed resources: not the unchecked school one, not a colleague's own, not free text.
    foreach ([["school:{$lab}"], ["group:{$colleagueOwn}"], ['Huerta escolar'], 'school:1'] as $invalid) {
        $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['resources' => $invalid]])
            ->assertUnprocessable()->assertJsonValidationErrors(['values.resources']);
    }

    // A resource removed from the group since drops out of the saved value.
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['resources' => ["school:{$garden}", "group:{$tv}"]]])->assertOk();
    $this->deleteJson("/api/v1/groups/{$group->id}/resources/{$tv}")->assertOk();
    $field = collect($this->getJson("/api/v1/units/{$unit->id}")->json('data.planner.fields'))->firstWhere('key', 'resources');
    expect($field['value'])->toBe(["school:{$garden}"]);

    // Checking everything again clears the value.
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['resources' => []]])->assertOk();
    expect($unit->refresh()->planner_values)->toBeNull();

    // Only the plan owner writes it.
    Sanctum::actingAs($director);
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['resources' => ["school:{$garden}"]]])->assertForbidden();
});

it('offers the program catalog and links objectives to its items', function () {
    [, $framework, $teacher, , , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id, 'name' => 'MCN 2022']);
    $item = CurricularItem::factory()->create([
        'curricular_catalog_id' => $catalog->id,
        'type' => CurricularItemType::GeneralCompetency,
        'name' => 'Comunicación',
        'source' => 'Progresiones de Aprendizaje 2022',
        'page' => '14',
    ]);
    $foreign = CurricularItem::factory()->create();
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/units/{$unit->id}/curricular-items")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Comunicación')
        ->assertJsonPath('data.0.source', 'Progresiones de Aprendizaje 2022')
        ->assertJsonPath('data.0.page', '14');

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$foreign->id]])
        ->assertUnprocessable();

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$item->id]])
        ->assertOk()
        ->assertJsonPath('data.curricular_items.0.catalog', 'MCN 2022');

    $this->getJson("/api/v1/units/{$unit->id}")
        ->assertJsonPath('data.objectives.0.curricular_items.0.id', $item->id);

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => []])
        ->assertOk();
    expect($objective->curricularItems()->count())->toBe(0);
});

it('returns an empty picker when the program has no catalog loaded', function () {
    [, , $teacher, , , $unit] = unitScreenSetup();
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/units/{$unit->id}/curricular-items")->assertOk()->assertJsonCount(0, 'data');
});

it('narrows a linked subject to its subtree plus the general competencies', function () {
    [, $framework, $teacher, , $subject, $unit] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $general = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id, 'type' => CurricularItemType::GeneralCompetency]);
    $math = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id, 'type' => CurricularItemType::Subject, 'name' => 'Matemática']);
    $strand = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id, 'parent_id' => $math->id, 'type' => CurricularItemType::Strand]);
    $history = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id, 'type' => CurricularItemType::Subject, 'name' => 'Historia']);
    $subject->forceFill(['curricular_item_id' => $math->id])->save();
    Sanctum::actingAs($teacher);

    $ids = collect($this->getJson("/api/v1/units/{$unit->id}/curricular-items")->json('data'))->pluck('id');

    expect($ids->all())->toEqualCanonicalizing([$general->id, $math->id, $strand->id])
        ->and($ids)->not->toContain($history->id);
});

it('gives «A mano» the accommodations by type with the students the viewer already sees', function () {
    [$school, , $teacher, $group, $subject, $unit] = unitScreenSetup();
    $ana = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Ana Pérez']);
    $beto = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Beto Ruiz']);
    $group->students()->attach([$ana->id => ['school_year' => 2026], $beto->id => ['school_year' => 2026]]);

    Accommodation::factory()->create(['student_id' => $ana->id, 'type' => 'Tiempo extendido', 'description' => 'Motivo sensible']);
    Accommodation::factory()->create(['student_id' => $beto->id, 'type' => 'Tiempo extendido']);
    // Scoped to a subject the teacher does not teach: not theirs to see.
    $otherSubject = Subject::factory()->create(['school_id' => $school->id]);
    $scoped = Accommodation::factory()->create(['student_id' => $beto->id, 'type' => 'Lectura en voz alta']);
    $scoped->subjects()->attach($otherSubject->id);

    Sanctum::actingAs($teacher);
    $response = $this->getJson("/api/v1/units/{$unit->id}/accommodations")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'Tiempo extendido')
        ->assertJsonPath('data.0.student_count', 2)
        ->assertJsonPath('data.0.students.0.full_name', 'Ana Pérez');
    expect($response->getContent())->not->toContain('Motivo sensible');

    Sanctum::actingAs(User::factory()->forSchool($school)->psychopedagogue()->create());
    $this->getJson("/api/v1/units/{$unit->id}/accommodations")->assertOk()->assertJsonCount(2, 'data');
});

it('lets only the plan owner write the planner and the objective items', function () {
    [$school, $framework, , , , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $item = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);

    $readers = [
        User::factory()->forSchool($school)->teacher()->create(),
        User::factory()->forSchool($school)->psychopedagogue()->create(),
        User::factory()->forSchool($school)->director()->create(),
    ];
    foreach ($readers as $user) {
        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['contents' => 'x']])->assertForbidden();
        $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$item->id]])
            ->assertForbidden();
    }

    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->teacher()->create());
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => ['contents' => 'x']])->assertNotFound();
    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => []])
        ->assertNotFound();

    expect($unit->refresh()->planner_values)->toBeNull()
        ->and($objective->curricularItems()->count())->toBe(0);
});

it('hides «A mano» from another teacher and another school', function () {
    [$school, , , , , $unit] = unitScreenSetup();

    Sanctum::actingAs(User::factory()->forSchool($school)->teacher()->create());
    $this->getJson("/api/v1/units/{$unit->id}/accommodations")->assertForbidden();
    $this->getJson("/api/v1/units/{$unit->id}/curricular-items")->assertForbidden();

    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->director()->create());
    $this->getJson("/api/v1/units/{$unit->id}/accommodations")->assertNotFound();
    $this->getJson("/api/v1/units/{$unit->id}/curricular-items")->assertNotFound();
});

it('gives the Programa anual «A mano» the same accommodations by type as the unit', function () {
    [$school, , $teacher, $group, , $unit] = unitScreenSetup();
    $plan = $unit->annualPlan;
    $ana = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Ana Pérez']);
    $beto = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Beto Ruiz']);
    $group->students()->attach([$ana->id => ['school_year' => 2026], $beto->id => ['school_year' => 2026]]);

    Accommodation::factory()->create(['student_id' => $ana->id, 'type' => 'Tiempo extendido', 'description' => 'Motivo sensible']);
    Accommodation::factory()->create(['student_id' => $beto->id, 'type' => 'Tiempo extendido']);
    $otherSubject = Subject::factory()->create(['school_id' => $school->id]);
    $scoped = Accommodation::factory()->create(['student_id' => $beto->id, 'type' => 'Lectura en voz alta']);
    $scoped->subjects()->attach($otherSubject->id);
    // A student of another group never shows up.
    $outsider = Student::factory()->create(['school_id' => $school->id]);
    Accommodation::factory()->create(['student_id' => $outsider->id, 'type' => 'Consignas cortas']);

    Sanctum::actingAs($teacher);
    $response = $this->getJson("/api/v1/annual-plans/{$plan->id}/accommodations")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'Tiempo extendido')
        ->assertJsonPath('data.0.student_count', 2)
        ->assertJsonPath('data.0.students.0.full_name', 'Ana Pérez');
    expect($response->getContent())->not->toContain('Motivo sensible')
        ->and($response->json('data'))->toEqual($this->getJson("/api/v1/units/{$unit->id}/accommodations")->json('data'));

    foreach ([
        User::factory()->forSchool($school)->psychopedagogue()->create(),
        User::factory()->forSchool($school)->director()->create(),
    ] as $reader) {
        Sanctum::actingAs($reader);
        $this->getJson("/api/v1/annual-plans/{$plan->id}/accommodations")->assertOk()->assertJsonCount(2, 'data');
    }
});

it('hides the Programa anual «A mano» from another teacher and another school', function () {
    [$school, , , , , $unit] = unitScreenSetup();
    $plan = $unit->annualPlan;

    Sanctum::actingAs(User::factory()->forSchool($school)->teacher()->create());
    $this->getJson("/api/v1/annual-plans/{$plan->id}/accommodations")->assertForbidden();

    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->director()->create());
    $this->getJson("/api/v1/annual-plans/{$plan->id}/accommodations")->assertNotFound();

    auth()->forgetGuards();
    $this->getJson("/api/v1/annual-plans/{$plan->id}/accommodations")->assertUnauthorized();
});

/**
 * Every write of the unit screen: «Guardar datos» (title and dates), the
 * planner, the objectives (written or picked from the catalog) and their
 * curricular items.
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
 */
function unitWrites(Unit $unit, UnitObjective $objective, CurricularItem $item): array
{
    return [
        'unit data' => ['patch', "/api/v1/units/{$unit->id}", ['name' => 'Ecuaciones II', 'start_date' => '2026-05-25', 'end_date' => '2026-06-26']],
        'planner' => ['patch', "/api/v1/units/{$unit->id}/planner", ['values' => ['contents' => 'x']]],
        'write objective' => ['post', "/api/v1/units/{$unit->id}/objectives", ['description' => 'Nuevo']],
        'objective from catalog' => ['post', "/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $item->id]],
        'edit objective' => ['patch', "/api/v1/unit-objectives/{$objective->id}", ['description' => 'Editado']],
        'objective items' => ['put', "/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$item->id]]],
        'delete objective' => ['delete', "/api/v1/unit-objectives/{$objective->id}", []],
    ];
}

it('makes the unit read-only in a group of a closed year, unless direction enabled loading', function () {
    [$school, $framework, $teacher, $group, , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $item = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    SchoolYear::query()->forceCreate([
        'school_id' => $school->id, 'year' => $group->school_year, 'status' => 'closed', 'closed_at' => now(),
    ]);
    app(SchoolYearCalendar::class)->forget();
    Sanctum::actingAs($teacher);

    // Reading still works, and says the group is read-only.
    $this->getJson("/api/v1/units/{$unit->id}")->assertOk()
        ->assertJsonPath('data.plan.group.year_closed', true)
        ->assertJsonPath('data.plan.group.read_only', true)
        ->assertJsonPath('data.plan.group.writable_until', null);

    foreach (unitWrites($unit, $objective, $item) as [$method, $url, $body]) {
        $this->json(strtoupper($method), $url, $body)
            ->assertForbidden()->assertJsonPath('code', 'school_year_closed');
    }
    expect($unit->refresh()->name)->toBe('Ecuaciones')
        ->and($unit->planner_values)->toBeNull()
        ->and(UnitObjective::query()->where('unit_id', $unit->id)->count())->toBe(1);

    GroupWriteWindow::query()->forceCreate([
        'school_id' => $school->id, 'group_id' => $group->id, 'reason' => 'Exámenes de febrero',
        'until_on' => now()->addMonth()->toDateString(),
        'enabled_by_id' => User::factory()->forSchool($school)->director()->create()->id,
    ]);
    app(SchoolYearCalendar::class)->forget();

    $this->getJson("/api/v1/units/{$unit->id}")->assertOk()
        ->assertJsonPath('data.plan.group.year_closed', true)
        ->assertJsonPath('data.plan.group.read_only', false)
        ->assertJsonPath('data.plan.group.writable_until', now()->addMonth()->toDateString());

    foreach (unitWrites($unit, $objective, $item) as [$method, $url, $body]) {
        $this->json(strtoupper($method), $url, $body)->assertSuccessful();
    }
    expect($unit->refresh()->name)->toBe('Ecuaciones II');
    $this->assertModelMissing($objective);
});

it('reports an open year\'s group as writable', function () {
    [, , $teacher, , , $unit] = unitScreenSetup();
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/units/{$unit->id}")->assertOk()
        ->assertJsonPath('data.plan.group.year_closed', false)
        ->assertJsonPath('data.plan.group.read_only', false);
});

it('adds an objective picked from the program catalog, with its text and citation', function () {
    [, $framework, $teacher, , , $unit] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id, 'name' => 'Progresiones 2022']);
    $item = CurricularItem::factory()->create([
        'curricular_catalog_id' => $catalog->id,
        'name' => 'Resuelve ecuaciones de primer grado con una incógnita',
        'source' => 'Progresiones de Aprendizaje 2022',
        'page' => '31',
    ]);
    Sanctum::actingAs($teacher);

    $response = $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $item->id])
        ->assertCreated()
        ->assertJsonPath('data.description', 'Resuelve ecuaciones de primer grado con una incógnita')
        ->assertJsonPath('data.position', 2)
        ->assertJsonPath('data.curricular_items.0.id', $item->id)
        ->assertJsonPath('data.curricular_items.0.catalog', 'Progresiones 2022')
        ->assertJsonPath('data.curricular_items.0.source', 'Progresiones de Aprendizaje 2022')
        ->assertJsonPath('data.curricular_items.0.page', '31');

    $this->getJson("/api/v1/units/{$unit->id}")
        ->assertJsonPath('data.objectives.1.id', $response->json('data.id'))
        ->assertJsonPath('data.objectives.1.curricular_items.0.id', $item->id);

    // Writing one's own objective still works, without any item.
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['description' => 'Uno propio'])
        ->assertCreated()->assertJsonPath('data.curricular_items', []);
    $this->postJson("/api/v1/units/{$unit->id}/objectives", [])->assertUnprocessable()->assertJsonValidationErrors('description');
});

it('only adds catalog objectives offered by the unit\'s program, and only for the plan owner', function () {
    [$school, $framework, $teacher, , , $unit] = unitScreenSetup();
    $item = CurricularItem::factory()->create([
        'curricular_catalog_id' => CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id])->id,
    ]);
    $foreign = CurricularItem::factory()->create();

    Sanctum::actingAs($teacher);
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $foreign->id])
        ->assertUnprocessable()->assertJsonValidationErrors('curricular_item_id');
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('curricular_item_id');

    foreach ([
        User::factory()->forSchool($school)->teacher()->create(),
        User::factory()->forSchool($school)->director()->create(),
        User::factory()->forSchool($school)->psychopedagogue()->create(),
    ] as $other) {
        Sanctum::actingAs($other);
        $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $item->id])
            ->assertForbidden();
    }

    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->teacher()->create());
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $item->id])->assertNotFound();

    expect(UnitObjective::query()->withoutGlobalScopes()->where('unit_id', $unit->id)->count())->toBe(1);
});

it('does not pick again an element that is already an objective of the unit', function () {
    [, $framework, $teacher, , , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $picked = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    $linked = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    $free = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    Sanctum::actingAs($teacher);

    $id = $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $picked->id])
        ->assertCreated()->json('data.id');
    // Picked twice: 422, no second objective.
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $picked->id])
        ->assertUnprocessable()->assertJsonValidationErrors('curricular_item_id');

    // Linked to a written objective: it already is an objective of the unit too.
    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$linked->id]])
        ->assertOk();
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $linked->id])
        ->assertUnprocessable()->assertJsonValidationErrors('curricular_item_id');

    expect(UnitObjective::query()->where('unit_id', $unit->id)->count())->toBe(2);

    // Another element still can be picked; and once the objective is
    // deleted, its element can be picked again.
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $free->id])->assertCreated();
    $this->deleteJson("/api/v1/unit-objectives/{$id}")->assertNoContent();
    $this->postJson("/api/v1/units/{$unit->id}/objectives", ['curricular_item_id' => $picked->id])->assertCreated();

    // Only within the unit: another unit of the plan may pick it.
    $other = Unit::factory()->create(['annual_plan_id' => $unit->annual_plan_id]);
    $this->postJson("/api/v1/units/{$other->id}/objectives", ['curricular_item_id' => $picked->id])->assertCreated();
});

it('does not open a unit of an individualized plan as screen 13', function () {
    [$school, $framework, $teacher, $group, $subject] = unitScreenSetup();
    $student = Student::factory()->create(['school_id' => $school->id]);
    $plan = AnnualPlan::factory()->create([
        'group_id' => $group->id,
        'subject_id' => $subject->id,
        'teacher_id' => $teacher->id,
        'curricular_framework_id' => $framework->id,
        'student_id' => $student->id,
        'year' => 2027,
    ]);
    $unit = Unit::factory()->create(['annual_plan_id' => $plan->id]);
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/units/{$unit->id}")->assertNotFound();
    $this->getJson("/api/v1/units/{$unit->id}/accommodations")->assertNotFound();
});

it('keeps an item that left the offered catalog saveable and removable', function () {
    [, $framework, $teacher, , , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $old = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    $new = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id]);
    Sanctum::actingAs($teacher);

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$old->id]])
        ->assertOk();

    // The catalog moves to another program: the old item is no longer offered.
    $catalog->forceFill(['curricular_framework_id' => CurricularFramework::factory()->create()->id])->save();
    $current = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $new->forceFill(['curricular_catalog_id' => $current->id])->save();

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$old->id, $new->id]])
        ->assertOk();
    expect($objective->curricularItems()->pluck('curricular_items.id')->all())->toEqualCanonicalizing([$old->id, $new->id]);

    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$new->id]])
        ->assertOk();
    // Once removed, it cannot be added back: it is not offered anymore.
    $this->putJson("/api/v1/unit-objectives/{$objective->id}/curricular-items", ['curricular_item_ids' => [$new->id, $old->id]])
        ->assertUnprocessable();
});

it('names each linked item\'s parent without a query per item', function () {
    [, $framework, $teacher, , , $unit, $objective] = unitScreenSetup();
    $catalog = CurricularCatalog::factory()->create(['curricular_framework_id' => $framework->id]);
    $parent = CurricularItem::factory()->create(['curricular_catalog_id' => $catalog->id, 'name' => 'Álgebra']);
    $children = CurricularItem::factory()->count(5)->create(['curricular_catalog_id' => $catalog->id, 'parent_id' => $parent->id]);
    $objective->curricularItems()->sync($children->pluck('id')->all());
    Sanctum::actingAs($teacher);

    DB::enableQueryLog();
    $this->getJson("/api/v1/units/{$unit->id}")
        ->assertOk()
        ->assertJsonPath('data.objectives.0.curricular_items.0.parent_name', 'Álgebra');
    $parentLookups = collect(DB::getQueryLog())
        ->filter(fn (array $q) => str_contains($q['query'], 'from "curricular_items"') && ! str_contains($q['query'], 'inner join'))
        ->count();
    expect($parentLookups)->toBeLessThanOrEqual(1);
});

// ── What the AI reads of the planner (ClickUp 1dfd3mc4bga, Eitán 2026-11-26) ─

it('gives the AI the filled planner fields and the checked resources, never record-only fields nor student data', function () {
    [$school, , $teacher, $group, , $unit] = unitScreenSetup();
    $director = User::factory()->forSchool($school)->director()->create();
    $colleague = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($group, $colleague);
    $student = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Lucía Secreta Gómez']);
    $student->groups()->attach($group, ['school_year' => now()->year]);

    Sanctum::actingAs($director);
    $garden = $this->postJson('/api/v1/school-resources', ['name' => 'Huerta escolar'])->json('data.id');
    $this->postJson('/api/v1/school-resources', ['name' => 'Laboratorio'])->assertCreated();
    $forAI = new SchoolPlannerField;
    $forAI->forceFill(['school_id' => $school->id, 'name' => 'Salida didáctica', 'description' => 'Si la unidad tiene salida',
        'purpose' => 'ai', 'type' => 'short_text', 'shown' => true, 'required_by_school' => false, 'position' => 1])->save();
    $recordOnly = new SchoolPlannerField;
    $recordOnly->forceFill(['school_id' => $school->id, 'name' => 'Código interno', 'purpose' => 'record',
        'type' => 'short_text', 'shown' => true, 'required_by_school' => false, 'position' => 2])->save();

    Sanctum::actingAs($teacher);
    $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Tele', 'visibility' => 'group'])->assertCreated();
    Sanctum::actingAs($colleague);
    $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Parlante', 'visibility' => 'own'])->assertCreated();

    Sanctum::actingAs($teacher);
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => [
        'problem_question' => '¿Cómo repartimos una pizza?',
        'duration_hours' => 12,
        "school_{$forAI->id}" => 'Visita a la feria',
        "school_{$recordOnly->id}" => 'MAT-07',
        'resources' => ["school:{$garden}"],
    ]])->assertOk();

    Tenancy::useSchool($school);
    $input = app(BuildUnitPlannerInput::class)($unit->refresh());

    expect($input['read'])->toBeTrue()
        ->and($input['reason'])->toBeNull()
        ->and(collect($input['values']['fields'])->pluck('value', 'name')->all())->toMatchArray([
            'Duración en horas' => 12,
            'Pregunta problematizadora' => '¿Cómo repartimos una pizza?',
            'Salida didáctica' => 'Visita a la feria',
        ])
        ->and(collect($input['values']['fields'])->firstWhere('name', 'Salida didáctica')['description'])->toBe('Si la unidad tiene salida')
        // Only filled fields are sent; the unchecked resource and a colleague's own are not.
        ->and(collect($input['values']['fields'])->pluck('name')->all())->not->toContain('Contenidos')
        ->and($input['values']['resources'])->toBe(['Laboratorio', 'Tele'])
        ->and($input['values']['differentiation'])->toBe('accommodation_input');
    $json = json_encode($input, JSON_UNESCAPED_UNICODE);
    expect($json)->not->toContain('MAT-07')
        ->and($json)->not->toContain('Código interno')
        ->and($json)->not->toContain('Parlante')
        ->and($json)->not->toContain('Lucía Secreta Gómez');
});

it('never lets a student name written in the planner reach the AI', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{}']]], 200)]);
    [$school, , $teacher, $group, , $unit] = unitScreenSetup();
    $student = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Ramiro Quintela']);
    $student->groups()->attach($group, ['school_year' => now()->year]);
    // A student of another group of the school: only the full name counts.
    $otherGroup = Group::factory()->create(['school_id' => $school->id]);
    $outsider = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Valentina Arocena']);
    $outsider->groups()->attach($otherGroup, ['school_year' => now()->year]);

    Sanctum::actingAs($teacher);
    $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Tablet de Ramiro', 'visibility' => 'group'])->assertCreated();
    $this->patchJson("/api/v1/units/{$unit->id}/planner", ['values' => [
        'teacher_notes' => 'Sentar a Ramiro adelante y a Valentina Arocena cerca de la puerta.',
        'contents' => 'Ecuaciones de primer grado',
    ]])->assertOk();

    Tenancy::useSchool($school);
    $input = app(BuildUnitPlannerInput::class)($unit->refresh());
    $values = collect($input['values']['fields'])->pluck('value', 'name');

    expect($values['Notas del docente'])->toBe('Sentar a … adelante y a … … cerca de la puerta.')
        ->and($values['Contenidos'])->toBe('Ecuaciones de primer grado')
        ->and($input['values']['resources'])->toContain('Tablet de …');

    $proposal = AIProposal::factory()->create([
        'school_id' => $school->id,
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::ClassSession,
        'input_parameters' => ['unit_id' => $unit->id, 'subject_id' => $unit->annualPlan->subject_id, 'duration_minutes' => 45],
    ]);
    $context = json_encode(app(BuildProposalContext::class)($proposal), JSON_UNESCAPED_UNICODE);
    expect($context)->not->toContain('Ramiro')
        ->and($context)->not->toContain('Arocena')
        ->and($context)->toContain('Sentar a … adelante');

    GenerateAIProposalJob::dispatchSync($proposal);
    Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Ramiro')
        && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Arocena')
        && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Sentar a … adelante'));
});

it('reads an empty planner as read and empty, and never reads a unit of another school', function () {
    [$school, , $teacher, $group, , $unit] = unitScreenSetup();
    [$otherSchool, , , , , $otherUnit] = unitScreenSetup();
    $otherUnit->forceFill(['planner_values' => ['problem_question' => 'Pregunta del otro colegio']])->save();

    $proposal = fn (Unit $target) => AIProposal::factory()->completed(['title' => 'x'])->create([
        'school_id' => $school->id,
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::ClassSession,
        'input_parameters' => ['unit_id' => $target->id, 'subject_id' => $unit->annualPlan->subject_id, 'duration_minutes' => 45],
    ]);

    Tenancy::useSchool($school);
    $own = app(BuildProposalContext::class)($proposal($unit))['unit_planner'];
    expect($own['read'])->toBeTrue()
        ->and($own['values']['fields'])->toBe([]);

    $foreign = app(BuildProposalContext::class)($proposal($otherUnit))['unit_planner'];
    expect($foreign['read'])->toBeFalse()
        ->and(json_encode($foreign))->not->toContain('otro colegio');
});

// ── Unit name, objectives and «solo míos» resources sent to the AI (ClickUp 1dfd3mc6fy9) ─

it('never sends a student name written in the unit name or in a chosen objective', function () {
    [$school, , $teacher, $group, , $unit, $objective] = unitScreenSetup();
    $student = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Ramiro Quintela']);
    $student->groups()->attach($group, ['school_year' => now()->year]);
    $unit->update(['name' => 'Ecuaciones con Ramiro']);
    $objective->forceFill(['description' => 'Que Quintela traduzca un enunciado'])->save();

    $proposal = AIProposal::factory()->create([
        'school_id' => $school->id,
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::ClassSession,
        'input_parameters' => ['unit_id' => $unit->id, 'unit_objective_ids' => [$objective->id], 'subject_id' => $unit->annualPlan->subject_id, 'duration_minutes' => 45],
    ]);
    Tenancy::useSchool($school);
    $context = app(BuildProposalContext::class)($proposal);

    expect($context['unit']['name'])->toBe('Ecuaciones con …')
        ->and($context['unit']['chosen_objectives'])->toBe(['Que … traduzca un enunciado'])
        ->and(json_encode($context, JSON_UNESCAPED_UNICODE))->not->toContain('Ramiro')
        ->and(json_encode($context, JSON_UNESCAPED_UNICODE))->not->toContain('Quintela');
});

it('sends the plan teacher\'s own resources only when that teacher asks for the class', function () {
    [$school, , $teacher, $group, $subject, $unit] = unitScreenSetup();
    $coTeacher = User::factory()->forSchool($school)->teacher()->create();
    $group->teachers()->attach($coTeacher, ['subject_id' => $subject->id]);

    Sanctum::actingAs($teacher);
    $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Tele', 'visibility' => 'group'])->assertCreated();
    $this->postJson("/api/v1/groups/{$group->id}/resources", ['name' => 'Mi proyector', 'visibility' => 'own'])->assertCreated();

    Tenancy::useSchool($school);
    $resourcesFor = function (User $requester) use ($school, $group, $unit): array {
        $proposal = AIProposal::factory()->create([
            'school_id' => $school->id,
            'group_id' => $group->id,
            'requested_by_id' => $requester->id,
            'type' => AIProposalType::ClassSession,
            'input_parameters' => ['unit_id' => $unit->id, 'subject_id' => $unit->annualPlan->subject_id, 'duration_minutes' => 45],
        ]);

        return app(BuildProposalContext::class)($proposal->refresh())['unit_planner']['values']['resources'];
    };

    expect($resourcesFor($teacher))->toBe(['Tele', 'Mi proyector'])
        ->and($resourcesFor($coTeacher))->toBe(['Tele']);
});
