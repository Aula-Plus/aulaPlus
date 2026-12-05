<?php

use App\Models\Group;
use App\Models\PersonalProgram;
use App\Models\School;
use App\Models\SchoolGrade;
use App\Models\Student;
use App\Models\StudentAnnualReview;
use App\Models\User;
use App\Notifications\PersonalProgramEditedNotification;
use App\Support\SchoolTime;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * PTP/PEI as a personal program (screen 06, ClickUp 1dfd3mc4bgc delivery 4,
 * PA-177): psychopedagogy creates it with the co-responsible teacher; both
 * edit and notify each other; «Síntesis de la situación» never reaches the
 * teacher; the school's list is psychopedagogy's.
 */
function ptpScenario(): array
{
    $school = School::factory()->create();
    $psycho = User::factory()->forSchool($school)->psychopedagogue()->create(['name' => 'Laura Ferrando']);
    $director = User::factory()->forSchool($school)->director()->create();
    $mariana = User::factory()->forSchool($school)->teacher()->create(['name' => 'Mariana López']);
    $other = User::factory()->forSchool($school)->teacher()->create();
    $year = SchoolTime::today()->year;
    [$fifth, $seventh] = SchoolGrade::query()->orderBy('position')->take(2)->get()->all();
    $groupA = Group::factory()->create(['school_id' => $school->id, 'name' => '5°A', 'school_year' => $year, 'school_grade_id' => $fifth->id]);
    $groupB = Group::factory()->create(['school_id' => $school->id, 'name' => '7°A', 'school_year' => $year, 'school_grade_id' => $seventh->id]);
    $tobias = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Tobías Correa']);
    $delfina = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Delfina Alonso']);
    $tobias->groups()->attach($groupA, ['school_year' => $year]);
    $delfina->groups()->attach($groupB, ['school_year' => $year]);
    $math = leadGroup($groupA, $mariana);
    leadGroup($groupB, $other);
    Tenancy::useSchool($school->id);

    return compact('school', 'psycho', 'director', 'mariana', 'other', 'groupA', 'groupB', 'tobias', 'delfina', 'math', 'fifth', 'seventh');
}

function ptpPayload(array $s, array $overrides = []): array
{
    return [
        'student_id' => $s['tobias']->id,
        'type' => 'support',
        'effective_from' => '2026-04-20',
        'co_teacher_id' => $s['mariana']->id,
        'participants' => 'Psicopedagogía, la docente y la familia',
        'strengths' => 'Aprende mejor con material concreto',
        'prioritized_objectives' => 'Comprender consignas escritas',
        'attendance_mode' => 'Cursado regular',
        'situation_summary' => 'Texto reservado de la síntesis',
        'parts' => [[
            'subject_id' => $s['math']->id,
            'objectives' => 'Representar medios y cuartos',
            'contents' => 'Medios, cuartos y reparto de un entero',
            'strategies' => 'Tiras y dibujos',
            'achievement_indicator' => 'Compara dos fracciones con apoyo',
        ]],
        ...$overrides,
    ];
}

it('lets psychopedagogy create a PTP with its general part, a part per subject and the co-responsible teacher', function () {
    Notification::fake();
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);

    $response = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->assertCreated();

    $response->assertJsonPath('data.type', 'support')
        ->assertJsonPath('data.co_teacher.name', 'Mariana López')
        ->assertJsonPath('data.group.name', '5°A')
        ->assertJsonPath('data.situation_summary', 'Texto reservado de la síntesis')
        ->assertJsonPath('data.parts.0.contents', 'Medios, cuartos y reparto de un entero')
        ->assertJsonPath('data.can.manage', true);

    $program = PersonalProgram::query()->sole();
    expect($program->school_id)->toBe($s['school']->id)
        ->and($program->created_by_id)->toBe($s['psycho']->id);
    Notification::assertSentTo($s['mariana'], PersonalProgramEditedNotification::class,
        fn ($notification) => $notification->toArray($s['mariana'])['action'] === 'created'
            && ! array_key_exists('student_name', $notification->toArray($s['mariana'])));
});

it('lists the school PTPs apart from the accommodations, with the review and a generación filter', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $this->postJson('/api/v1/personal-programs', ptpPayload($s))->assertCreated();
    $this->postJson('/api/v1/personal-programs', ptpPayload($s, [
        'student_id' => $s['delfina']->id, 'type' => 'enrichment', 'co_teacher_id' => $s['other']->id, 'parts' => [],
    ]))->assertCreated();
    StudentAnnualReview::create([
        'student_id' => $s['tobias']->id, 'school_year' => SchoolTime::today()->year,
        'reviewed_on' => SchoolTime::today()->toDateString(), 'reviewed_by_id' => $s['psycho']->id,
    ]);

    $all = $this->getJson('/api/v1/personal-programs')->assertOk();
    expect(collect($all->json('data'))->pluck('student.name')->all())->toBe(['Delfina Alonso', 'Tobías Correa']);
    $tobias = collect($all->json('data'))->firstWhere('student.name', 'Tobías Correa');
    expect($tobias['parts'][0]['subject']['id'])->toBe($s['math']->id)
        ->and($tobias['annual_review']['reviewed_by'])->toBe('Laura Ferrando')
        ->and($tobias)->not->toHaveKey('situation_summary');
    expect(collect($all->json('filters.grades'))->pluck('id')->all())->toEqualCanonicalizing([$s['fifth']->id, $s['seventh']->id]);

    $filtered = $this->getJson('/api/v1/personal-programs?school_grade_id='.$s['seventh']->id)->assertOk();
    expect(collect($filtered->json('data'))->pluck('student.name')->all())->toBe(['Delfina Alonso']);
});

it('keeps the school list to psychopedagogy', function (string $role) {
    $s = ptpScenario();
    Sanctum::actingAs($s[$role]);

    $this->getJson('/api/v1/personal-programs')->assertForbidden();
})->with(['director', 'mariana']);

it('lets only psychopedagogy create a PTP', function (string $role) {
    $s = ptpScenario();
    Sanctum::actingAs($s[$role]);

    $this->postJson('/api/v1/personal-programs', ptpPayload($s, ['situation_summary' => null]))->assertForbidden();
    expect(PersonalProgram::query()->count())->toBe(0);
})->with(['director', 'mariana']);

it('never sends the situation summary to the co-responsible teacher, who edits the rest and notifies psychopedagogy', function () {
    Notification::fake();
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    Sanctum::actingAs($s['mariana']);
    $show = $this->getJson("/api/v1/personal-programs/{$id}")->assertOk();
    expect($show->json('data'))->not->toHaveKey('situation_summary')
        ->and($show->json('data.can.update'))->toBeTrue()
        ->and($show->json('data.can.manage'))->toBeFalse();
    expect($show->getContent())->not->toContain('Texto reservado');

    $this->patchJson("/api/v1/personal-programs/{$id}", [
        'strengths' => 'Trabaja bien en pareja',
        'parts' => [['subject_id' => $s['math']->id, 'teacher_notes' => 'Se ve en la unidad 1, en el reparto']],
    ])->assertOk()->assertJsonPath('data.parts.0.teacher_notes', 'Se ve en la unidad 1, en el reparto');

    Notification::assertSentTo($s['psycho'], PersonalProgramEditedNotification::class,
        fn ($notification) => $notification->toArray($s['psycho'])['action'] === 'edited'
            && $notification->toArray($s['psycho'])['edited_by_name'] === 'Mariana López');
    expect(PersonalProgram::query()->sole()->situation_summary)->toBe('Texto reservado de la síntesis');
});

it('does not let the teacher write the summary, the type, the date or who is co-responsible', function (string $field, mixed $value) {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    Sanctum::actingAs($s['mariana']);
    $this->patchJson("/api/v1/personal-programs/{$id}", [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['situation_summary', 'otra cosa'],
    ['type', 'enrichment'],
    ['effective_from', '2026-01-01'],
    ['co_teacher_id', 1],
]);

it('notifies the co-responsible teacher when psychopedagogy edits, and lets direction only read', function () {
    Notification::fake();
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    $this->patchJson("/api/v1/personal-programs/{$id}", ['attendance_mode' => 'Cursado con apoyo'])->assertOk();
    Notification::assertSentTo($s['mariana'], PersonalProgramEditedNotification::class,
        fn ($notification) => $notification->toArray($s['mariana'])['action'] === 'edited');

    Sanctum::actingAs($s['director']);
    $this->getJson("/api/v1/personal-programs/{$id}")->assertOk()
        ->assertJsonPath('data.situation_summary', 'Texto reservado de la síntesis')
        ->assertJsonPath('data.can.update', false);
    $this->patchJson("/api/v1/personal-programs/{$id}", ['strengths' => 'x'])->assertForbidden();
});

it('keeps a PTP from a teacher who is not co-responsible', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    Sanctum::actingAs($s['other']);
    $this->getJson("/api/v1/personal-programs/{$id}")->assertForbidden();
    $this->patchJson("/api/v1/personal-programs/{$id}", ['strengths' => 'x'])->assertForbidden();
    $this->getJson("/api/v1/students/{$s['tobias']->id}/personal-programs")->assertOk()->assertJsonCount(0, 'data');
});

it('ends the co-responsible teacher access once they no longer teach the student', function () {
    Notification::fake();
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    // Direction takes Mariana off 5°A.
    $s['groupA']->teachers()->detach($s['mariana']->id);
    Notification::fake();

    Sanctum::actingAs($s['mariana']);
    $this->getJson("/api/v1/personal-programs/{$id}")->assertForbidden();
    $this->patchJson("/api/v1/personal-programs/{$id}", ['strengths' => 'x'])->assertForbidden();

    Sanctum::actingAs($s['psycho']);
    $this->patchJson("/api/v1/personal-programs/{$id}", ['attendance_mode' => 'Cursado con apoyo'])->assertOk();
    Notification::assertNotSentTo($s['mariana'], PersonalProgramEditedNotification::class);
});

it('lists a student PTPs for those who may open them, in the file', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $this->postJson('/api/v1/personal-programs', ptpPayload($s))->assertCreated();

    $this->getJson("/api/v1/students/{$s['tobias']->id}/personal-programs")->assertOk()
        ->assertJsonPath('data.0.subjects.0', $s['math']->name)
        ->assertJsonPath('can_create', true)
        ->assertJsonPath('co_teacher_options', [['id' => $s['mariana']->id, 'name' => 'Mariana López']]);

    Sanctum::actingAs($s['mariana']);
    $this->getJson("/api/v1/students/{$s['tobias']->id}/personal-programs")->assertOk()
        ->assertJsonPath('data.0.can_update', true)
        ->assertJsonPath('can_create', false)
        ->assertJsonPath('co_teacher_options', []);
});

it('isolates another school', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $id = $this->postJson('/api/v1/personal-programs', ptpPayload($s))->json('data.id');

    $outsider = User::factory()->forSchool(School::factory()->create())->psychopedagogue()->create();
    Sanctum::actingAs($outsider);
    Tenancy::useSchool($outsider->school_id);

    $this->getJson("/api/v1/personal-programs/{$id}")->assertNotFound();
    $this->patchJson("/api/v1/personal-programs/{$id}", ['strengths' => 'x'])->assertNotFound();
    $this->getJson('/api/v1/personal-programs')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/students/{$s['tobias']->id}/personal-programs")->assertNotFound();
    $this->postJson('/api/v1/personal-programs', ptpPayload($s))->assertUnprocessable()
        ->assertJsonValidationErrors(['student_id', 'co_teacher_id', 'parts.0.subject_id']);
});

it('validates the PTP', function (array $overrides, string $error) {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);

    $this->postJson('/api/v1/personal-programs', ptpPayload($s, $overrides))->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'no type' => [['type' => null], 'type'],
    'unknown type' => [['type' => 'other'], 'type'],
    'bad date' => [['effective_from' => '20/04/2026'], 'effective_from'],
    'no co-teacher' => [['co_teacher_id' => null], 'co_teacher_id'],
    'repeated subject' => [['parts' => [['subject_id' => 1], ['subject_id' => 1]]], 'parts.1.subject_id'],
    'too long' => [['strengths' => str_repeat('a', 5001)], 'strengths'],
]);

it('requires a co-responsible teacher who teaches the student', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);

    $this->postJson('/api/v1/personal-programs', ptpPayload($s, ['co_teacher_id' => $s['other']->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('co_teacher_id');
    $this->postJson('/api/v1/personal-programs', ptpPayload($s, ['co_teacher_id' => $s['director']->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('co_teacher_id');
});

it('requires a session', function () {
    $this->getJson('/api/v1/personal-programs')->assertUnauthorized();
    $this->postJson('/api/v1/personal-programs', [])->assertUnauthorized();
});

it('puts a student with a PTP in the yearly review and in the group dot', function () {
    $s = ptpScenario();
    Sanctum::actingAs($s['psycho']);
    $this->postJson('/api/v1/personal-programs', ptpPayload($s, ['parts' => []]))->assertCreated();

    $review = collect($this->getJson('/api/v1/annual-reviews')->assertOk()->json('data'))->firstWhere('student.id', $s['tobias']->id);
    expect($review['personal_programs_count'])->toBe(1)
        ->and($review['accommodations_in_force_count'])->toBe(0);

    $students = collect($this->getJson("/api/v1/groups/{$s['groupA']->id}/tracking")->assertOk()->json('data.students'));
    expect($students->firstWhere('id', $s['tobias']->id)['has_support'])->toBeTrue();
});
