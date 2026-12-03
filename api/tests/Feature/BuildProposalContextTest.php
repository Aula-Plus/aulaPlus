<?php

use App\Actions\AI\BuildProposalContext;
use App\Enums\AIProposalStatus;
use App\Enums\AIProposalType;
use App\Jobs\GenerateAIProposalJob;
use App\Models\Accommodation;
use App\Models\AIProposal;
use App\Models\AnnualPlan;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Group;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Builds the context for a proposal whose group has students with active
 * accommodations, then returns [context, group, students] for the assertions.
 */
function buildContextForGroupWithStudents(array $overrides = []): array
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create([
        'school_id' => $school->id,
        'group_profile' => ['focus' => 'convivencia'],
    ]);

    $studentA = Student::factory()->create([
        'school_id' => $school->id,
        'full_name' => 'Juanita Distinctive Testname',
        'has_therapeutic_companion' => true,
    ]);
    $studentB = Student::factory()->create([
        'school_id' => $school->id,
        'full_name' => 'Pedro Otro Apellido',
    ]);
    $group->students()->attach($studentA, ['school_year' => now()->year]);
    $group->students()->attach($studentB, ['school_year' => now()->year]);

    Accommodation::factory()->create([
        'student_id' => $studentA->id,
        'school_id' => $school->id,
        'focus_area' => 'literacy',
        'active' => true,
    ]);
    Accommodation::factory()->create([
        'student_id' => $studentA->id,
        'school_id' => $school->id,
        'focus_area' => 'literacy',
        'active' => false,
    ]);

    $proposal = AIProposal::factory()->create(array_merge([
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::Unit,
        'input_parameters' => ['focus' => 'fracciones'],
    ], $overrides));

    $context = Tenancy::forSchool($school, fn () => (new BuildProposalContext)($proposal));

    return [$context, $studentA, $studentB];
}

it('never sends any student full_name in the built context', function () {
    [$context, $studentA, $studentB] = buildContextForGroupWithStudents();

    $encoded = json_encode($context);

    expect($encoded)->not->toContain($studentA->full_name);
    expect($encoded)->not->toContain($studentB->full_name);
    expect($encoded)->not->toContain('Distinctive');
});

it('aggregates the student cohort without counting accommodations', function () {
    [$context] = buildContextForGroupWithStudents();

    $summary = $context['student_cohort_summary'];

    // PO, ClickUp 86e3jpzdr: how many students have an accommodation is never
    // sent — accommodations go as «Lo que recibe la IA» instead.
    expect($summary)->toBe(['total_students' => 2, 'with_therapeutic_companion' => 1]);
});

it('references a personalised target student by an opaque id, never by name', function () {
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'full_name' => 'Target Secret Name',
        'learning_profile' => ['reading' => 'needs support'],
    ]);
    $group->students()->attach($student, ['school_year' => now()->year]);

    $proposal = AIProposal::factory()->create([
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::AnnualPlan,
        'input_parameters' => ['student_id' => $student->id],
    ]);

    $context = Tenancy::forSchool($school, fn () => (new BuildProposalContext)($proposal));

    expect($context['target_student']['ref'])->toBe('Student #1')
        ->and($context['target_student']['learning_profile'])->toBe(['reading' => 'needs support'])
        ->and(json_encode($context))->not->toContain('Target Secret Name');
});

/**
 * A group with one student and accommodations that differ in one thing each,
 * labelled by focus_area so the assertions read what reached the model.
 */
function contextScopeScenario(): array
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $math = Subject::factory()->create(['school_id' => $school->id]);
    $science = Subject::factory()->create(['school_id' => $school->id]);
    leadGroup($group, $teacher, $math);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $group->students()->attach($student, ['school_year' => now()->year]);

    $make = fn (string $focusArea, array $attributes = []) => Accommodation::factory()->create([
        'student_id' => $student->id,
        'focus_area' => $focusArea,
        'type' => $focusArea,
        'starts_on' => now()->subMonth()->toDateString(),
        ...$attributes,
    ]);

    $make('general');
    $make('pending', ['requires_external_approval' => true, 'approved' => null]);
    $make('rejected', ['requires_external_approval' => true, 'approved' => false]);
    $make('approved', ['requires_external_approval' => true, 'approved' => true]);
    $make('inactive', ['active' => false]);
    $make('future', ['starts_on' => now()->addWeek()->toDateString()]);
    $make('math')->subjects()->attach($math);
    $make('science')->subjects()->attach($science);
    $make('written', ['assessment_types' => ['written']]);

    return compact('school', 'teacher', 'group', 'math', 'science', 'student');
}

function contextFor(array $scenario, AIProposalType $type, array $parameters): array
{
    $proposal = AIProposal::factory()->create([
        'group_id' => $scenario['group']->id,
        'requested_by_id' => $scenario['teacher']->id,
        'type' => $type,
        'input_parameters' => $parameters,
    ]);

    return Tenancy::forSchool($scenario['school'], fn () => (new BuildProposalContext)($proposal));
}

/** The actions in «Lo que recibe la IA» (the scenario sets type = focus_area). */
function focusAreas(array $context): array
{
    return collect($context['accommodation_input'])
        ->pluck('action')->sort()->values()->all();
}

it('only sends accommodations in force: active, approved when required and already started', function () {
    $scenario = contextScopeScenario();

    $context = contextFor($scenario, AIProposalType::ClassSession, ['focus' => 'fracciones']);

    // No subject in the request: cut to what the requesting teacher sees
    // (general + the subjects they teach in the group: math, not science).
    expect(focusAreas($context))->toBe(['approved', 'general', 'math', 'written']);
});

it('cuts a request without subject to what the requester can see on screen', function () {
    $scenario = contextScopeScenario();
    $psychopedagogue = User::factory()->forSchool($scenario['school'])->psychopedagogue()->create();
    $otherTeacher = User::factory()->forSchool($scenario['school'])->teacher()->create();
    leadGroup($scenario['group'], $otherTeacher, $scenario['science']);

    $as = fn (User $requester) => focusAreas(contextFor(
        [...$scenario, 'teacher' => $requester],
        AIProposalType::ClassSession,
        ['focus' => 'fracciones'],
    ));

    // A teacher of science never gets the math-only accommodation, and vice
    // versa; psychopedagogy (school-wide, sees them all) gets every one.
    expect($as($otherTeacher))->toBe(['approved', 'general', 'science', 'written'])
        ->and($as($scenario['teacher']))->toBe(['approved', 'general', 'math', 'written'])
        ->and($as($psychopedagogue))->toBe(['approved', 'general', 'math', 'science', 'written']);
});

it('keeps the subject filter, not the requester\'s, when the request has a subject', function () {
    $scenario = contextScopeScenario();
    $psychopedagogue = User::factory()->forSchool($scenario['school'])->psychopedagogue()->create();

    $context = contextFor([...$scenario, 'teacher' => $psychopedagogue], AIProposalType::ClassSession, [
        'subject_id' => $scenario['science']->id,
        'focus' => 'x',
    ]);

    expect(focusAreas($context))->toBe(['approved', 'general', 'science', 'written']);
});

it('only sends the general accommodations and those of the requested subject', function () {
    $scenario = contextScopeScenario();

    $context = contextFor($scenario, AIProposalType::AnnualPlan, [
        'subject_id' => $scenario['math']->id,
        'student_id' => $scenario['student']->id,
    ]);

    expect(focusAreas($context))->toBe(['approved', 'general', 'math', 'written'])
        ->and(collect($context['target_student']['active_accommodations'])->pluck('focus_area')->sort()->values()->all())
        ->toBe(['approved', 'general', 'math', 'written']);
});

it('takes the subject of the annual plan a unit belongs to', function () {
    $scenario = contextScopeScenario();
    $psychopedagogue = User::factory()->forSchool($scenario['school'])->psychopedagogue()->create();
    $plan = AnnualPlan::factory()->create([
        'school_id' => $scenario['school']->id,
        'group_id' => $scenario['group']->id,
        'subject_id' => $scenario['science']->id,
        'teacher_id' => $scenario['teacher']->id,
    ]);

    $context = contextFor(
        [...$scenario, 'teacher' => $psychopedagogue],
        AIProposalType::Unit,
        ['annual_plan_id' => $plan->id, 'focus' => 'x'],
    );

    // Psychopedagogy sees every accommodation: only the subject filter cuts
    // (science, not math).
    expect(focusAreas($context))->toBe(['approved', 'general', 'science', 'written']);
});

it('never sends a teacher the accommodations of a colleague\'s subject inherited from their unit or plan', function () {
    $scenario = contextScopeScenario();
    $colleague = User::factory()->forSchool($scenario['school'])->teacher()->create();
    leadGroup($scenario['group'], $colleague, $scenario['science']);
    $plan = AnnualPlan::factory()->create([
        'school_id' => $scenario['school']->id,
        'group_id' => $scenario['group']->id,
        'subject_id' => $scenario['science']->id,
        'teacher_id' => $colleague->id,
    ]);
    $unit = Unit::factory()->create(['annual_plan_id' => $plan->id]);

    // The math teacher asks over the science colleague's plan and unit: the
    // science-only accommodation (hidden from them on screen) never goes.
    $viaPlan = contextFor($scenario, AIProposalType::Unit, ['annual_plan_id' => $plan->id, 'focus' => 'x']);
    $viaUnit = contextFor($scenario, AIProposalType::ClassSession, ['unit_id' => $unit->id, 'focus' => 'x']);

    expect(focusAreas($viaPlan))->toBe(['approved', 'general', 'written'])
        ->and(focusAreas($viaUnit))->toBe(['approved', 'general', 'written']);

    // The colleague who teaches science still gets it.
    expect(focusAreas(contextFor(
        [...$scenario, 'teacher' => $colleague],
        AIProposalType::ClassSession,
        ['unit_id' => $unit->id, 'focus' => 'x'],
    )))->toBe(['approved', 'general', 'science', 'written']);
});

it('sends an action once whatever its casing or spacing', function () {
    $scenario = accommodationInputScenario();
    [$first, $second] = $scenario['students'];
    $make = $scenario['make'];

    $make($first, 'Dar 15 minutos más en escritos', ['category' => 'access']);
    $make($second, '  dar 15  MINUTOS más en escritos ', ['category' => 'access']);

    $context = contextFor($scenario, AIProposalType::ClassSession, ['subject_id' => $scenario['math']->id, 'focus' => 'x']);

    expect(collect($context['accommodation_input'])->pluck('action')->all())
        ->toBe(['Dar 15 minutos más en escritos']);
});

it('only sends the accommodations that cover the requested assessment type', function () {
    $scenario = contextScopeScenario();

    $oral = contextFor($scenario, AIProposalType::Assessment, [
        'subject_id' => $scenario['math']->id,
        'assessment_type' => 'oral',
        'focus' => 'x',
    ]);
    $written = contextFor($scenario, AIProposalType::Assessment, [
        'subject_id' => $scenario['math']->id,
        'assessment_type' => 'written',
        'focus' => 'x',
    ]);

    expect(focusAreas($oral))->toBe(['approved', 'general', 'math'])
        ->and(focusAreas($written))->toBe(['approved', 'general', 'math', 'written']);
});

it('sends no past results of other units', function () {
    // PO, ClickUp 86e3jpzdr (latest decision): the AI no longer receives the
    // narrative psychopedagogy publishes — it states how many students have
    // each accommodation, which identifies someone in a small group. Group
    // performance may only come from assessments of the unit being planned,
    // and assessments are not tied to a unit yet, so none qualifies.
    $scenario = contextScopeScenario();
    $assessment = Assessment::factory()->create([
        'school_id' => $scenario['school']->id,
        'group_id' => $scenario['group']->id,
        'subject_id' => $scenario['math']->id,
        'teacher_id' => $scenario['teacher']->id,
        'type' => 'written',
        'administered_at' => now()->subWeek()->toDateString(),
    ]);
    AssessmentResult::factory()->create([
        'assessment_id' => $assessment->id,
        'student_id' => $scenario['student']->id,
        'score' => 3.75,
    ]);

    foreach ([
        contextFor($scenario, AIProposalType::ClassSession, ['focus' => 'fracciones']),
        contextFor($scenario, AIProposalType::Assessment, [
            'subject_id' => $scenario['math']->id,
            'assessment_type' => 'written',
            'focus' => 'x',
        ]),
    ] as $context) {
        $sent = json_encode($context);

        expect($context)->not->toHaveKeys(['group_accommodation_summary', 'recent_performance'])
            ->and($sent)->not->toContain('3.75');
    }
});

/**
 * «Lo que recibe la IA» (ClickUp 86e3jpzdr, PO 24/10): built from the
 * accommodations psychopedagogy confirmed, as pedagogical actions with their
 * subject, never naming a student or saying how many have each one.
 */
function accommodationInputScenario(): array
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $math = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    $students = Student::factory()->count(3)->sequence(
        ['full_name' => 'Valentina Rocamora'],
        ['full_name' => 'Bruno Echeverri'],
        ['full_name' => 'Tomás Saravia'],
    )->create(['school_id' => $school->id]);

    foreach ($students as $student) {
        $group->students()->attach($student, ['school_year' => now()->year]);
    }

    // The requester teaches math in the group, as a real requester would.
    leadGroup($group, $teacher, $math);

    $make = fn (Student $student, string $type, array $attributes = []) => Accommodation::factory()->create([
        'student_id' => $student->id,
        'type' => $type,
        'focus_area' => 'diagnóstico reservado',
        'description' => 'detalle clínico reservado',
        'starts_on' => now()->subMonth()->toDateString(),
        ...$attributes,
    ]);

    return compact('school', 'teacher', 'group', 'math', 'students', 'make');
}

it('sends each confirmed accommodation once, as a pedagogical action with its subjects', function () {
    $scenario = accommodationInputScenario();
    [$first, $second, $third] = $scenario['students'];
    $make = $scenario['make'];

    // Two students with the same action and scope: one line, no count.
    $make($first, 'Dar 15 minutos más en escritos', ['category' => 'access', 'assessment_types' => ['written']]);
    $make($second, 'Dar 15 minutos más en escritos', ['category' => 'access', 'assessment_types' => ['written']]);
    $make($third, 'Leer las consignas en voz baja', ['category' => 'access'])->subjects()->attach($scenario['math']);
    $make($third, 'Propuesta de Dirección sin confirmar', ['review_status' => 'pending']);
    $make($third, 'Propuesta devuelta', ['review_status' => 'returned']);
    $make($third, 'Propuesta confirmada', ['review_status' => 'confirmed', 'reviewed_at' => now()]);

    $context = contextFor($scenario, AIProposalType::ClassSession, ['subject_id' => $scenario['math']->id, 'focus' => 'fracciones']);
    $sent = json_encode($context, JSON_UNESCAPED_UNICODE);

    expect($context['accommodation_input'])->toBe([
        ['action' => 'Dar 15 minutos más en escritos', 'category' => 'access', 'subjects' => 'all', 'assessment_types' => ['written']],
        ['action' => 'Leer las consignas en voz baja', 'category' => 'access', 'subjects' => ['Matemática'], 'assessment_types' => 'all'],
        ['action' => 'Propuesta confirmada', 'category' => $context['accommodation_input'][2]['category'], 'subjects' => 'all', 'assessment_types' => 'all'],
    ])
        ->and($sent)->not->toContain('sin confirmar')
        ->and($sent)->not->toContain('devuelta')
        ->and($sent)->not->toContain('reservado')
        ->and($sent)->not->toContain('Valentina');
});

it('drops an accommodation whose action names a student of the group', function () {
    $scenario = accommodationInputScenario();
    [$first] = $scenario['students'];
    $make = $scenario['make'];

    $make($first, 'Sentar a Valentina adelante');
    $make($first, 'Usar apoyo visual');

    $context = contextFor($scenario, AIProposalType::ClassSession, ['subject_id' => $scenario['math']->id, 'focus' => 'fracciones']);

    expect(collect($context['accommodation_input'])->pluck('action')->all())->toBe(['Usar apoyo visual'])
        ->and(json_encode($context))->not->toContain('Valentina');
});

// ── No student names inside the target student's profiles (ClickUp 1dfd3mc6fy9) ─

it('replaces student names in both profiles and each focus_area, keeping the rest, in context_sent and in the body sent', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{}']], 'stop_reason' => 'end_turn'], 200)]);
    $school = School::factory()->create();
    $requester = User::factory()->forSchool($school)->psychopedagogue()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'full_name' => 'Lucía Pereyra',
        'learning_profile' => [
            'reading' => 'Lucia lee despacio',
            'notes' => ['strengths' => ['PEREYRA dibuja muy bien', 'oralidad'], 'level' => 3],
        ],
        'individual_profile' => ['summary' => 'Necesita apoyo; Pereyra trabaja mejor en pareja', 'reviewed' => true],
    ]);
    $classmate = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Bruno Ferreira']);
    $group->students()->attach($student, ['school_year' => now()->year]);
    $group->students()->attach($classmate, ['school_year' => now()->year]);
    Accommodation::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'focus_area' => 'Lectura en voz alta con Bruno',
        'active' => true,
    ]);

    $proposal = AIProposal::factory()->create([
        'group_id' => $group->id,
        'requested_by_id' => $requester->id,
        'type' => AIProposalType::AnnualPlan,
        'input_parameters' => ['student_id' => $student->id],
        'status' => AIProposalStatus::Pending,
    ]);

    GenerateAIProposalJob::dispatchSync($proposal);

    $target = $proposal->refresh()->context_sent['target_student'];
    expect($target['learning_profile'])->toBe([
        'reading' => '… lee despacio',
        'notes' => ['strengths' => ['… dibuja muy bien', 'oralidad'], 'level' => 3],
    ])
        ->and($target['individual_profile'])->toBe(['summary' => 'Necesita apoyo; … trabaja mejor en pareja', 'reviewed' => true])
        ->and($target['active_accommodations'][0]['focus_area'])->toBe('Lectura en voz alta con …');

    $sent = 0;
    Http::assertSent(function (Request $request) use (&$sent) {
        $sent++;
        $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

        return ! str_contains(mb_strtolower($body), 'pereyra')
            && ! str_contains(mb_strtolower($body), 'lucia')
            && ! str_contains($body, 'Lucía')
            && ! str_contains($body, 'Bruno')
            && str_contains($body, 'dibuja muy bien')
            && str_contains($body, 'Lectura en voz alta con …');
    });
    expect($sent)->toBeGreaterThan(0);
});

it('also replaces student names written as keys of a profile, at any depth, without losing values', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{}']], 'stop_reason' => 'end_turn'], 200)]);
    $school = School::factory()->create();
    $requester = User::factory()->forSchool($school)->psychopedagogue()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'full_name' => 'Lucía Pereyra',
        'learning_profile' => [
            'Pereyra' => 'lee despacio',
            'Lucía' => 'escribe con apoyo',
            'details' => ['notas de Lucía' => ['trabaja en pareja'], 'level' => 2],
        ],
        'individual_profile' => ['summary' => ['Pereyra Lucía' => true]],
    ]);
    $group->students()->attach($student, ['school_year' => now()->year]);

    $proposal = AIProposal::factory()->create([
        'group_id' => $group->id,
        'requested_by_id' => $requester->id,
        'type' => AIProposalType::AnnualPlan,
        'input_parameters' => ['student_id' => $student->id],
        'status' => AIProposalStatus::Pending,
    ]);

    GenerateAIProposalJob::dispatchSync($proposal);

    $target = $proposal->refresh()->context_sent['target_student'];
    expect($target['learning_profile'])->toBe([
        '…' => 'lee despacio',
        '… (2)' => 'escribe con apoyo',
        'details' => ['notas de …' => ['trabaja en pareja'], 'level' => 2],
    ])
        ->and($target['individual_profile'])->toBe(['summary' => ['… …' => true]]);

    $sent = 0;
    Http::assertSent(function (Request $request) use (&$sent) {
        $sent++;
        $body = mb_strtolower(json_encode($request->data(), JSON_UNESCAPED_UNICODE));

        return ! str_contains($body, 'pereyra')
            && ! str_contains($body, 'lucía')
            && ! str_contains($body, 'lucia')
            && str_contains($body, 'lee despacio')
            && str_contains($body, 'escribe con apoyo')
            && str_contains($body, 'trabaja en pareja');
    });
    expect($sent)->toBeGreaterThan(0);
});
