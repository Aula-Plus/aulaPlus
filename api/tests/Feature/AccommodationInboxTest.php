<?php

use App\Enums\AccommodationReviewStatus;
use App\Enums\ReportDocumentStatus;
use App\Http\Controllers\AccommodationInboxController;
use App\Models\Accommodation;
use App\Models\AccommodationProposal;
use App\Models\Barrier;
use App\Models\Group;
use App\Models\ReportDocument;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentAnnualReview;
use App\Models\User;
use App\Support\SchoolTime;
use App\Support\Tenancy;
use Laravel\Sanctum\Sanctum;

/**
 * «Ajustes y PTP» (screen 06, ClickUp 1dfd3mc4bgc): psychopedagogy's inbox
 * of every accommodation of the school, the yearly review and the barrier
 * registered from «Nuevo ajuste». Only psychopedagogy enters (P06-DEC-07).
 */
function inboxScenario(): array
{
    $school = School::factory()->create();
    $psycho = User::factory()->forSchool($school)->psychopedagogue()->create(['name' => 'Laura Ferrando']);
    $director = User::factory()->forSchool($school)->director()->create(['name' => 'Adriana Ruiz']);
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $year = SchoolTime::today()->year;
    $groupA = Group::factory()->create(['school_id' => $school->id, 'name' => '5.°A', 'school_year' => $year]);
    $groupB = Group::factory()->create(['school_id' => $school->id, 'name' => '2°EMS-A', 'school_year' => $year]);
    $tobias = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Tobías Correa']);
    $lucia = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Lucía Pereyra']);
    $tobias->groups()->attach($groupA, ['school_year' => $year]);
    $lucia->groups()->attach($groupB, ['school_year' => $year]);
    leadGroup($groupA, $teacher);

    return compact('school', 'psycho', 'director', 'teacher', 'groupA', 'groupB', 'tobias', 'lucia', 'year');
}

it('puts the open proposals under «Te toca» and the accommodations in force below, per student (PA-144)', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'teacher' => $teacher, 'groupA' => $groupA, 'tobias' => $tobias, 'lucia' => $lucia] = inboxScenario();

    $inForce = Accommodation::factory()->create([
        'school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Objetivos propios en Matemática',
        'category' => 'content', 'created_by_id' => $psycho->id,
    ]);
    $barrier = Barrier::factory()->create(['school_id' => $school->id, 'student_id' => $tobias->id, 'description' => 'Lectura de textos largos']);
    $barrier->accommodations()->attach($inForce->id, ['proposed_by_id' => $psycho->id, 'validated' => false]);

    Accommodation::factory()->proposal()->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Anticipar los cambios de actividad',
        'category' => 'access', 'proposed_by_id' => $director->id, 'proposed_as' => 'director',
    ]);
    Accommodation::factory()->proposal(AccommodationReviewStatus::Returned)->create([
        'school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Consigna de un paso',
        'category' => 'access', 'proposed_by_id' => $teacher->id, 'proposed_as' => 'teacher',
    ]);
    Accommodation::factory()->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Dado de baja', 'active' => false,
    ]);
    Accommodation::factory()->proposal(AccommodationReviewStatus::Withdrawn)->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Retirada',
    ]);
    Accommodation::factory()->proposal(AccommodationReviewStatus::Rejected)->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Rechazada',
    ]);
    Accommodation::factory()->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Sin tipo', 'category' => null,
    ]);
    // Another school's accommodation never shows.
    Accommodation::factory()->create();

    Sanctum::actingAs($psycho);

    $response = $this->getJson('/api/v1/accommodation-inbox')->assertOk()
        ->assertJsonPath('students_status', 'in_force')
        ->assertJsonPath('meta.total', 2);

    $toDo = collect($response->json('to_do'));
    expect($toDo->pluck('type')->all())->toBe(['Anticipar los cambios de actividad', 'Consigna de un paso'])
        ->and($toDo->pluck('inbox_status')->all())->toBe(['pending', 'returned'])
        ->and($toDo[1]['student']['name'])->toBe('Tobías Correa')
        ->and($toDo[1]['group']['name'])->toBe('5.°A')
        ->and($toDo[1]['proposed_by_name'])->toBe($teacher->name);

    // By name: Lucía before Tobías; only what is in force.
    $students = collect($response->json('students'));
    expect($students->pluck('student.name')->all())->toBe(['Lucía Pereyra', 'Tobías Correa'])
        ->and($students[0]['count'])->toBe(1)
        ->and($students[0]['accommodations'][0]['type'])->toBe('Sin tipo')
        ->and($students[1]['group']['name'])->toBe('5.°A');

    $row = $students[1]['accommodations'][0];
    expect($row['inbox_status'])->toBe('in_force')
        ->and($row['type'])->toBe('Objetivos propios en Matemática')
        ->and($row['barriers'][0]['description'])->toBe('Lectura de textos largos')
        ->and($row['confirmed_by_name'])->toBe('Laura Ferrando');

    // The status filter narrows «Te toca» or chooses what is listed per student.
    $this->getJson('/api/v1/accommodation-inbox?status=pending')->assertOk()
        ->assertJsonCount(1, 'to_do')->assertJsonPath('to_do.0.type', 'Anticipar los cambios de actividad')
        ->assertJsonPath('students_status', null)->assertJsonCount(0, 'students');
    $this->getJson('/api/v1/accommodation-inbox?status=inactive')->assertOk()
        ->assertJsonCount(0, 'to_do')
        ->assertJsonPath('students_status', 'inactive')
        ->assertJsonPath('students.0.accommodations.0.type', 'Dado de baja');
    $this->getJson('/api/v1/accommodation-inbox?status=rejected')->assertOk()
        ->assertJsonPath('students.0.accommodations.0.type', 'Rechazada');

    // The group and type filters apply to both parts.
    $this->getJson("/api/v1/accommodation-inbox?group_id={$groupA->id}")->assertOk()
        ->assertJsonCount(1, 'to_do')->assertJsonPath('to_do.0.type', 'Consigna de un paso')
        ->assertJsonCount(1, 'students')->assertJsonPath('students.0.student.name', 'Tobías Correa');
    $this->getJson('/api/v1/accommodation-inbox?category=none')->assertOk()
        ->assertJsonCount(0, 'to_do')
        ->assertJsonCount(1, 'students')->assertJsonPath('students.0.accommodations.0.type', 'Sin tipo');

    $this->getJson('/api/v1/accommodation-inbox?status=anything')->assertUnprocessable();
    $this->getJson('/api/v1/accommodation-inbox?group_id='.Group::factory()->create()->id)->assertUnprocessable();
});

it('shows a teacher\'s proposal to psychopedagogy with who proposed it and what they observed', function () {
    ['school' => $school, 'psycho' => $psycho, 'teacher' => $teacher, 'tobias' => $tobias] = inboxScenario();
    Sanctum::actingAs($teacher);
    $this->postJson("/api/v1/students/{$tobias->id}/accommodations", [
        'type' => 'Consigna de un paso', 'category' => 'access', 'description' => 'Separar la consigna en dos pasos.',
        'focus_area' => 'matemática', 'review_due_date' => SchoolTime::today()->toDateString(), 'review_recipients' => 'role',
        'observation' => 'En fracciones, pudo resolver cuando recibió un paso por vez.',
    ])->assertCreated();

    Sanctum::actingAs($psycho);

    $this->getJson('/api/v1/accommodation-inbox')->assertOk()
        ->assertJsonCount(1, 'to_do')
        ->assertJsonPath('to_do.0.proposed_as', 'teacher')
        ->assertJsonPath('to_do.0.proposed_by_name', $teacher->name)
        ->assertJsonPath('to_do.0.observation', 'En fracciones, pudo resolver cuando recibió un paso por vez.')
        ->assertJsonPath('to_do.0.student.name', 'Tobías Correa');
});

it('leaves out the accommodations and report proposals of withdrawn (soft-deleted) students', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'tobias' => $tobias, 'lucia' => $lucia] = inboxScenario();
    Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Sigue']);
    Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Egresado']);
    Accommodation::factory()->proposal()->create([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'type' => 'Propuesta de un egresado', 'proposed_by_id' => $director->id,
    ]);
    Tenancy::forSchool($school, function () use ($lucia, $psycho): void {
        $report = ReportDocument::create([
            'student_id' => $lucia->id, 'uploaded_by_id' => $psycho->id,
            'path' => 'x.pdf', 'original_name' => 'x.pdf', 'format' => 'pdf', 'size' => 10,
            'status' => ReportDocumentStatus::Proposed, 'pages' => ['x'], 'anonymized_pages' => ['x'],
        ]);
        AccommodationProposal::create([
            'report_document_id' => $report->id, 'student_id' => $lucia->id, 'type' => 'Tiempo extendido',
            'category' => 'access', 'description' => 'x', 'focus_area' => 'lectura', 'basis' => 'explicit',
        ]);
        $lucia->delete();
    });

    Sanctum::actingAs($psycho);

    $this->getJson('/api/v1/accommodation-inbox')->assertOk()
        ->assertJsonCount(0, 'to_do')
        ->assertJsonCount(1, 'students')
        ->assertJsonPath('students.0.student.id', $tobias->id)
        ->assertJsonPath('students.0.accommodations.0.type', 'Sigue')
        ->assertJsonCount(0, 'report_proposals');
});

it('filters the status in SQL and paginates the students', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'tobias' => $tobias] = inboxScenario();
    Student::factory()->count(AccommodationInboxController::PER_PAGE + 1)->create(['school_id' => $school->id])
        ->each(fn (Student $student) => Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]));
    Accommodation::factory()->proposal()->create([
        'school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Pendiente', 'proposed_by_id' => $director->id,
    ]);
    Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Baja', 'active' => false]);
    // Legacy external approval never granted: not effective, so «De baja» in SQL as in PHP.
    Accommodation::factory()->create([
        'school_id' => $school->id, 'student_id' => $tobias->id, 'type' => 'Sin aprobar',
        'requires_external_approval' => true, 'approved' => null,
    ]);

    Sanctum::actingAs($psycho);

    // Tobías has nothing in force: only the students with one count.
    $this->getJson('/api/v1/accommodation-inbox')->assertOk()
        ->assertJsonCount(AccommodationInboxController::PER_PAGE, 'students')
        ->assertJsonCount(1, 'to_do')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', AccommodationInboxController::PER_PAGE + 1);
    $this->getJson('/api/v1/accommodation-inbox?page=2')->assertOk()
        ->assertJsonCount(1, 'students')
        ->assertJsonPath('meta.current_page', 2);

    $inactive = $this->getJson('/api/v1/accommodation-inbox?status=inactive')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->json('students.0.accommodations');
    expect(collect($inactive)->pluck('type')->all())->toEqualCanonicalizing(['Baja', 'Sin aprobar'])
        ->and(collect($inactive)->pluck('inbox_status')->unique()->all())->toBe(['inactive']);
    $this->getJson('/api/v1/accommodation-inbox?page=0')->assertUnprocessable();
});

it('keeps the inbox away from teachers and direction', function () {
    ['teacher' => $teacher, 'director' => $director] = inboxScenario();

    foreach ([$teacher, $director] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/accommodation-inbox')->assertForbidden();
        $this->getJson('/api/v1/annual-reviews')->assertForbidden();
        $this->getJson('/api/v1/annual-reviews/pending')->assertForbidden();
    }
});

it('lists the reports still waiting without their file name or content', function () {
    ['school' => $school, 'psycho' => $psycho, 'tobias' => $tobias] = inboxScenario();

    Tenancy::forSchool($school, function () use ($tobias, $psycho): void {
        $report = ReportDocument::create([
            'student_id' => $tobias->id, 'uploaded_by_id' => $psycho->id,
            'path' => 'x.pdf', 'original_name' => 'Informe_neuropsicologico_2026.pdf', 'format' => 'pdf', 'size' => 10,
            'status' => ReportDocumentStatus::Proposed, 'pages' => ['x'], 'anonymized_pages' => ['x'],
        ]);
        foreach (['Lectura en voz alta', 'Tiempo extendido'] as $type) {
            AccommodationProposal::create([
                'report_document_id' => $report->id, 'student_id' => $tobias->id, 'type' => $type,
                'category' => 'access', 'description' => 'Contenido reservado.', 'focus_area' => 'lectura', 'basis' => 'explicit',
            ]);
        }
    });

    Sanctum::actingAs($psycho);
    $response = $this->getJson('/api/v1/accommodation-inbox')->assertOk()
        ->assertJsonCount(1, 'report_proposals')
        ->assertJsonPath('report_proposals.0.pending_count', 2)
        ->assertJsonPath('report_proposals.0.student.name', 'Tobías Correa')
        ->assertJsonPath('report_proposals.0.group.name', '5.°A');

    expect($response->getContent())->not->toContain('Informe_neuropsicologico_2026.pdf')
        ->not->toContain('Contenido reservado.');

    $this->getJson('/api/v1/accommodation-inbox?status=in_force')->assertOk()->assertJsonCount(0, 'report_proposals');
});

it('lists the students to review and marks this year’s review with date and who', function () {
    ['school' => $school, 'psycho' => $psycho, 'tobias' => $tobias, 'lucia' => $lucia, 'year' => $year] = inboxScenario();
    Accommodation::factory()->count(2)->create(['school_id' => $school->id, 'student_id' => $tobias->id]);
    Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $lucia->id]);
    // Only a switched-off accommodation: nothing to review.
    $other = Student::factory()->create(['school_id' => $school->id]);
    Accommodation::factory()->create(['school_id' => $school->id, 'student_id' => $other->id, 'active' => false]);
    Tenancy::forSchool($school, fn () => StudentAnnualReview::query()->create([
        'student_id' => $lucia->id, 'school_year' => $year - 1,
        'reviewed_on' => ($year - 1).'-11-28', 'reviewed_by_id' => $psycho->id,
    ]));

    Sanctum::actingAs($psycho);

    $this->getJson('/api/v1/annual-reviews')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.student.name', 'Lucía Pereyra')
        ->assertJsonPath('data.0.last_review.reviewed_on', ($year - 1).'-11-28')
        ->assertJsonPath('data.0.reviewed_this_year', false)
        ->assertJsonPath('data.1.student.name', 'Tobías Correa')
        ->assertJsonPath('data.1.accommodations_in_force_count', 2)
        ->assertJsonPath('data.1.group.name', '5.°A')
        ->assertJsonPath('data.1.last_review', null);

    $this->getJson('/api/v1/annual-reviews/pending')->assertOk()->assertJsonPath('data.count', 2);

    $this->postJson("/api/v1/students/{$tobias->id}/annual-review")->assertCreated()
        ->assertJsonPath('data.reviewed_on', SchoolTime::today()->toDateString())
        ->assertJsonPath('data.reviewed_by_name', 'Laura Ferrando');
    // Marking twice the same year keeps one row.
    $this->postJson("/api/v1/students/{$tobias->id}/annual-review")->assertCreated();
    expect(StudentAnnualReview::query()->where('student_id', $tobias->id)->count())->toBe(1);

    $this->getJson('/api/v1/annual-reviews/pending')->assertOk()->assertJsonPath('data.count', 1);
    // Nothing was switched off by a missing review (P06-DEC-04).
    expect(Accommodation::query()->where('student_id', $lucia->id)->effective()->count())->toBe(1);
});

it('lets only psychopedagogy mark a review, and only for its own school', function () {
    ['teacher' => $teacher, 'director' => $director, 'psycho' => $psycho, 'tobias' => $tobias] = inboxScenario();

    foreach ([$teacher, $director] as $user) {
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/students/{$tobias->id}/annual-review")->assertForbidden();
    }

    Sanctum::actingAs($psycho);
    $this->postJson('/api/v1/students/'.Student::factory()->create()->id.'/annual-review')->assertNotFound();
});

it('registers a barrier for a student from «Nuevo ajuste», psychopedagogy only', function () {
    ['psycho' => $psycho, 'teacher' => $teacher, 'director' => $director, 'tobias' => $tobias] = inboxScenario();

    Sanctum::actingAs($psycho);
    $barrierId = $this->postJson("/api/v1/students/{$tobias->id}/barriers", [
        'description' => 'Lectura de textos largos',
    ])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/students/{$tobias->id}/barriers")->assertOk()
        ->assertJsonPath('data.0.id', $barrierId)
        ->assertJsonPath('data.0.description', 'Lectura de textos largos');

    $this->postJson("/api/v1/students/{$tobias->id}/barriers", [])->assertUnprocessable()
        ->assertJsonValidationErrorFor('description');

    foreach ([$teacher, $director] as $user) {
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/students/{$tobias->id}/barriers", ['description' => 'x'])->assertForbidden();
        $this->getJson("/api/v1/students/{$tobias->id}/barriers")->assertForbidden();
    }
});
