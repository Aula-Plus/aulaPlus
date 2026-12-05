<?php

use App\Http\Controllers\MeetingSheetController;
use App\Models\CalendarEvent;
use App\Models\Comment;
use App\Models\Group;
use App\Models\MeetingSheet;
use App\Models\MeetingSheetType;
use App\Models\PsychopedagogyMeeting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TherapeuticCompanion;
use App\Models\TherapeuticCompanionSpecification;
use App\Models\User;
use App\Notifications\CalendarEventCancelledNotification;
use App\Notifications\CalendarEventInvitedNotification;
use App\Notifications\CalendarEventRescheduledNotification;
use App\Notifications\CalendarEventUninvitedNotification;
use App\Notifications\MeetingActionAssignedNotification;
use App\Notifications\MeetingSheetFragmentNotification;
use App\Support\SchoolTime;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * «Espacio de psicopedagogía» (screen 10, ClickUp 1dfd3mc4bge): agenda,
 * therapeutic companions and meeting sheets. No teacher enters; direction
 * sees the administrative part only; nothing reaches a file before
 * psychopedagogy confirms the split.
 */
function spaceScenario(): array
{
    $school = School::factory()->create();
    $psycho = User::factory()->forSchool($school)->psychopedagogue()->create(['name' => 'Laura Ferrando']);
    $director = User::factory()->forSchool($school)->director()->create(['name' => 'Adriana Ruiz']);
    $mariana = User::factory()->forSchool($school)->teacher()->create(['name' => 'Mariana López']);
    $nico = User::factory()->forSchool($school)->teacher()->create(['name' => 'Pablo Gómez']);
    $year = SchoolTime::today()->year;
    $groupA = Group::factory()->create(['school_id' => $school->id, 'name' => '2°EMS-A', 'school_year' => $year]);
    $groupB = Group::factory()->create(['school_id' => $school->id, 'name' => '3°EMS-B', 'school_year' => $year]);
    $lucia = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Lucía Pereyra']);
    $nicolas = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Nicolás Sosa']);
    $lucia->groups()->attach($groupA, ['school_year' => $year]);
    $nicolas->groups()->attach($groupB, ['school_year' => $year]);
    leadGroup($groupA, $mariana);
    leadGroup($groupB, $nico);
    $types = MeetingSheetType::withoutGlobalScopes()->where('school_id', $school->id)->orderBy('position')->get();

    return compact('school', 'psycho', 'director', 'mariana', 'nico', 'groupA', 'groupB', 'lucia', 'nicolas', 'types');
}

/**
 * The companion's role rows (ClickUp 1dfd3mc4bge delivery 2): subject (null =
 * «Todas»), moment and what the companion does.
 *
 * @return list<array<string, mixed>>
 */
function companionRows(string $activity = 'Apoyo en el aula', ?int $subjectId = null, ?string $moment = null): array
{
    return [['subject_id' => $subjectId, 'moment' => $moment, 'activity' => $activity]];
}

it('starts every school with the three sheet types', function () {
    ['types' => $types] = spaceScenario();

    expect($types->pluck('name')->all())->toBe(['Reunión de profesores', 'Entrevista con familia', 'Reunión con equipo tratante']);
});

it('keeps every teacher out of the whole space', function () {
    ['mariana' => $teacher, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($teacher);

    $this->getJson('/api/v1/psychopedagogy/overview')->assertForbidden();
    $this->getJson('/api/v1/psychopedagogy/meetings')->assertForbidden();
    $this->getJson('/api/v1/psychopedagogy/staff')->assertForbidden();
    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'individual_session', 'scheduled_on' => '2026-11-16', 'start_time' => '10:00', 'student_id' => $lucia->id,
    ])->assertForbidden();
    $this->getJson('/api/v1/psychopedagogy/companions')->assertForbidden();
    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'X', 'weekly_hours' => 2, 'days' => ['monday'], 'specifications' => companionRows(),
    ])->assertForbidden();
    $this->getJson('/api/v1/psychopedagogy/sheets')->assertForbidden();
    $this->postJson('/api/v1/psychopedagogy/sheets', [
        'meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'student_ids' => [$lucia->id], 'content' => 'x',
    ])->assertForbidden();
    $this->getJson('/api/v1/meeting-sheet-types')->assertForbidden();
});

it('lets psychopedagogy load a companion with its role rows and direction see it without what the companion does', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'lucia' => $lucia] = spaceScenario();
    $math = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);

    Sanctum::actingAs($psycho);
    $id = $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6,
        'days' => ['tuesday', 'thursday'], 'specifications' => [
            ['subject_id' => null, 'moment' => 'Recreos', 'activity' => 'Acompaña la integración con el grupo'],
            ['subject_id' => $math->id, 'moment' => 'Evaluaciones escritas', 'activity' => 'Le lee la consigna'],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.specifications.0.subject', null)
        ->assertJsonPath('data.specifications.0.moment', 'Recreos')
        ->assertJsonPath('data.specifications.1.subject.name', 'Matemática')
        ->assertJsonPath('data.specifications.1.activity', 'Le lee la consigna')
        ->assertJsonPath('data.ended_on', null)->json('data.id');
    expect($lucia->fresh()->has_therapeutic_companion)->toBeTrue();

    $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()
        ->assertJsonCount(2, 'data.0.specifications')
        ->assertJsonPath('data.0.specifications.1.activity', 'Le lee la consigna');
    // Sending the rows replaces them all; leaving them out keeps them.
    $this->patchJson("/api/v1/psychopedagogy/companions/{$id}", ['weekly_hours' => 4, 'specifications' => [
        ['subject_id' => $math->id, 'moment' => '  ', 'activity' => 'Le lee la consigna'],
    ]])->assertOk()
        ->assertJsonPath('data.weekly_hours', 4)
        ->assertJsonCount(1, 'data.specifications')
        ->assertJsonPath('data.specifications.0.moment', null);
    $this->patchJson("/api/v1/psychopedagogy/companions/{$id}", ['weekly_hours' => 5])->assertOk()
        ->assertJsonCount(1, 'data.specifications');
    $this->patchJson("/api/v1/psychopedagogy/companions/{$id}", ['weekly_hours' => 4])->assertOk();
    expect(TherapeuticCompanionSpecification::withoutGlobalScopes()->count())->toBe(1);

    Sanctum::actingAs($director);
    $row = $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()->json('data.0');
    expect($row['name'])->toBe('Romina Silva')
        ->and($row['student']['name'])->toBe('Lucía Pereyra')
        ->and($row['group']['name'])->toBe('2°EMS-A')
        ->and($row['weekly_hours'])->toEqual(4)
        ->and($row['days'])->toBe(['tuesday', 'thursday'])
        // The full role rows, what the companion does included (Eitán, 03/12).
        ->and($row['specifications'])->toBe([['id' => $row['specifications'][0]['id'], 'subject' => ['id' => $math->id, 'name' => 'Matemática'], 'moment' => null, 'activity' => 'Le lee la consigna']])
        ->and($row)->not->toHaveKey('role');
    $this->getJson('/api/v1/psychopedagogy/overview')->assertOk()->assertJsonPath('data.active_companions', 1);
    // Direction reads, never edits nor ends.
    $this->patchJson("/api/v1/psychopedagogy/companions/{$id}", ['weekly_hours' => 2])->assertForbidden();
    $this->postJson("/api/v1/psychopedagogy/companions/{$id}/end", ['ended_on' => SchoolTime::today()->toDateString()])->assertForbidden();
    // Ending replaced deleting: there is no delete route.
    $this->deleteJson("/api/v1/psychopedagogy/companions/{$id}")->assertStatus(405);
    expect(TherapeuticCompanion::withoutGlobalScopes()->findOrFail($id)->ended_on)->toBeNull();
});

it('ends a companion with a date and keeps it in the history only psychopedagogy reads', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'mariana' => $teacher, 'lucia' => $lucia] = spaceScenario();
    Sanctum::actingAs($psycho);
    $old = $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['monday'], 'specifications' => companionRows(),
    ])->assertCreated()->json('data.id');
    $today = SchoolTime::today()->toDateString();

    $this->postJson("/api/v1/psychopedagogy/companions/{$old}/end", ['ended_on' => $today])->assertOk()
        ->assertJsonPath('data.ended_on', $today);
    expect($lucia->fresh()->has_therapeutic_companion)->toBeFalse();
    // Not twice, and an ended companion is no longer edited.
    $this->postJson("/api/v1/psychopedagogy/companions/{$old}/end", ['ended_on' => $today])
        ->assertUnprocessable()->assertJsonValidationErrors(['ended_on']);
    $this->patchJson("/api/v1/psychopedagogy/companions/{$old}", ['weekly_hours' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors(['ended_on']);

    $new = $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'Diego Núñez', 'weekly_hours' => 4, 'days' => ['friday'], 'specifications' => companionRows(),
    ])->assertCreated()->json('data.id');
    expect($lucia->fresh()->has_therapeutic_companion)->toBeTrue();

    // Psychopedagogy: the current one first, then the history.
    $rows = $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($rows[0]['id'])->toBe($new)
        ->and($rows[0]['ended_on'])->toBeNull()
        ->and($rows[1]['id'])->toBe($old)
        ->and($rows[1]['ended_on'])->toBe($today);
    $this->getJson('/api/v1/psychopedagogy/overview')->assertOk()->assertJsonPath('data.active_companions', 1);
    $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertOk()
        ->assertJsonCount(1, 'data.therapeutic_companions')
        ->assertJsonPath('data.therapeutic_companions.0.name', 'Diego Núñez');

    // Direction: only the current ones.
    Sanctum::actingAs($director);
    $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $new);
    $this->getJson('/api/v1/psychopedagogy/overview')->assertOk()->assertJsonPath('data.active_companions', 1);

    // The teacher's file row: only the current one.
    Sanctum::actingAs($teacher);
    $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertOk()
        ->assertJsonCount(1, 'data.therapeutic_companions')
        ->assertJsonPath('data.therapeutic_companions.0.name', 'Diego Núñez');
    $this->postJson("/api/v1/psychopedagogy/companions/{$new}/end", ['ended_on' => $today])->assertForbidden();
    expect(TherapeuticCompanion::withoutGlobalScopes()->findOrFail($new)->ended_on)->toBeNull();
});

it('validates the end date of a companion', function () {
    ['psycho' => $psycho, 'lucia' => $lucia] = spaceScenario();
    Sanctum::actingAs($psycho);
    $id = $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['monday'], 'specifications' => companionRows(),
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/psychopedagogy/companions/{$id}/end", [])
        ->assertUnprocessable()->assertJsonValidationErrors(['ended_on']);
    $this->postJson("/api/v1/psychopedagogy/companions/{$id}/end", ['ended_on' => '20/11/2026'])
        ->assertUnprocessable()->assertJsonValidationErrors(['ended_on']);
    // An end date in the future would make it stop being current today.
    $this->postJson("/api/v1/psychopedagogy/companions/{$id}/end", ['ended_on' => SchoolTime::today()->addDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors(['ended_on']);
    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'X', 'weekly_hours' => 2, 'days' => ['monday'], 'specifications' => companionRows(), 'ended_on' => '2026-01-01',
    ])->assertCreated()->assertJsonPath('data.ended_on', null);
    expect($lucia->fresh()->has_therapeutic_companion)->toBeTrue();
});

it('shows the current companion with its role rows in the file to its teacher and psychopedagogy, to direction without what they do, and to nobody else', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'mariana' => $teacher, 'nico' => $otherTeacher, 'lucia' => $lucia] = spaceScenario();
    $math = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    Tenancy::forSchool($school, function () use ($lucia, $math) {
        $companion = TherapeuticCompanion::create([
            'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['tuesday'],
        ]);
        $companion->specifications()->create(['subject_id' => $math->id, 'moment' => 'Evaluaciones', 'activity' => 'Le lee la consigna', 'position' => 0]);
    });

    Sanctum::actingAs($teacher);
    $companion = $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertOk()->json('data.therapeutic_companions.0');
    expect($companion['name'])->toBe('Romina Silva')
        ->and($companion['days'])->toBe(['tuesday'])
        ->and($companion['specifications'][0])->toMatchArray([
            'subject' => ['id' => $math->id, 'name' => 'Matemática'], 'moment' => 'Evaluaciones', 'activity' => 'Le lee la consigna',
        ])
        ->and($companion)->not->toHaveKey('role');

    // A teacher who doesn't teach Lucía can't open her file.
    Sanctum::actingAs($otherTeacher);
    $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertForbidden();

    Sanctum::actingAs($psycho);
    $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertOk()
        ->assertJsonPath('data.therapeutic_companions.0.specifications.0.activity', 'Le lee la consigna');

    // Direction sees the full rows too, what the companion does included (Eitán, 03/12).
    Sanctum::actingAs($director);
    $seen = $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertOk()->json('data.therapeutic_companions.0');
    expect($seen['name'])->toBe('Romina Silva')
        ->and($seen['specifications'][0])->toBe([
            'id' => $seen['specifications'][0]['id'], 'subject' => ['id' => $math->id, 'name' => 'Matemática'],
            'moment' => 'Evaluaciones', 'activity' => 'Le lee la consigna',
        ]);
});

it('validates the companion record', function () {
    ['psycho' => $psycho, 'lucia' => $lucia] = spaceScenario();
    Sanctum::actingAs($psycho);

    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => '', 'weekly_hours' => 0, 'days' => ['funday'], 'specifications' => companionRows(),
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'weekly_hours', 'days.0']);
    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => Student::factory()->create()->id, 'name' => 'X', 'weekly_hours' => 2, 'days' => ['monday'], 'specifications' => companionRows(),
    ])->assertUnprocessable()->assertJsonValidationErrors(['student_id']);
});

it('schedules a session, marks it done and leaves the note in the file, «solo Psicopedagogía» by default', function () {
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $teacher, 'lucia' => $lucia, 'groupA' => $groupA, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);

    $session = $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'individual_session', 'scheduled_on' => '2026-11-16', 'start_time' => '10:00', 'student_id' => $lucia->id,
        'attendee_ids' => [$psycho->id],
    ])->assertCreated()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.student.name', 'Lucía Pereyra')->json('data.id');
    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $types[0]->id, 'scheduled_on' => '2026-11-18', 'start_time' => '14:00',
        'group_id' => $groupA->id, 'attendee_ids' => [$psycho->id, $teacher->id],
    ])->assertCreated()->assertJsonPath('data.sheet_type.name', 'Reunión de profesores');
    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'scheduled_on' => '2026-11-18', 'start_time' => '14:00',
    ])->assertUnprocessable()->assertJsonValidationErrors(['meeting_sheet_type_id']);

    $this->postJson("/api/v1/psychopedagogy/meetings/{$session}/complete", ['note' => 'Trabajamos la lectura de consignas.'])
        ->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.has_note', true);
    $this->postJson("/api/v1/psychopedagogy/meetings/{$session}/complete")->assertUnprocessable();

    $note = Comment::withoutGlobalScopes()->where('commentable_id', $lucia->id)->sole();
    expect($note->content)->toBe('Trabajamos la lectura de consignas.')
        ->and($note->visible_to)->toBe(['psychopedagogue'])
        ->and($note->isVisibleTo($teacher))->toBeFalse()
        ->and($note->isVisibleTo($director))->toBeFalse();

    $this->getJson('/api/v1/psychopedagogy/meetings?week=2026-11-18')->assertOk()->assertJsonCount(2, 'data');

    // Direction: how many of each type, never with whom.
    Sanctum::actingAs($director);
    $overview = $this->getJson('/api/v1/psychopedagogy/overview?week=2026-11-18')->assertOk()->json('data');
    expect($overview['meetings_this_week'])->toBe(2)
        ->and(collect($overview['workload'])->firstWhere('key', 'individual_session')['count'])->toBe(1)
        ->and(collect($overview['workload'])->firstWhere('name', 'Reunión de profesores')['count'])->toBe(1)
        ->and(json_encode($overview))->not->toContain('Lucía');
    $this->getJson('/api/v1/psychopedagogy/meetings')->assertForbidden();
    $this->postJson("/api/v1/psychopedagogy/meetings/{$session}/complete")->assertForbidden();
});

it('splits a teachers meeting about two students, lands each fragment in its file with its scope and notifies accordingly', function () {
    Notification::fake();
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $mariana, 'nico' => $nico, 'groupA' => $groupA,
        'lucia' => $lucia, 'nicolas' => $nicolas, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);

    $sheetId = $this->postJson('/api/v1/psychopedagogy/sheets', [
        'meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'group_id' => $groupA->id,
        'attendee_ids' => [$psycho->id, $mariana->id],
        'student_ids' => [$lucia->id, $nicolas->id],
        'content' => 'Se repasó el tiempo extendido de Lucía y el objetivo ampliado de Nicolás.',
        'fragments' => [
            ['student_id' => $lucia->id, 'content' => 'El tiempo extendido viene funcionando.', 'scope' => 'everyone'],
            ['student_id' => $nicolas->id, 'content' => 'Objetivo ampliado en sistemas de ecuaciones.', 'scope' => 'psychopedagogue'],
        ],
        'actions' => [
            ['description' => 'Confirmar con Lucía si el tiempo extendido alcanza', 'owner_id' => $mariana->id, 'due_on' => '2026-11-27'],
            ['description' => 'Ver con Nicolás otro desafío', 'owner_id' => $psycho->id, 'due_on' => '2026-12-04'],
        ],
    ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonCount(2, 'data.fragments')->json('data.id');

    // Nothing reaches a file nor anyone before the confirmation.
    expect(Comment::withoutGlobalScopes()->count())->toBe(0);
    Notification::assertNothingSent();
    Sanctum::actingAs($mariana);
    $this->getJson('/api/v1/meeting-actions/mine')->assertOk()->assertJsonCount(0, 'data');

    // «Editar antes»: the draft can be corrected.
    Sanctum::actingAs($psycho);
    $sheet = $this->getJson("/api/v1/psychopedagogy/sheets/{$sheetId}")->assertOk()->json('data');
    $payload = [
        'meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'group_id' => $groupA->id,
        'attendee_ids' => [$psycho->id, $mariana->id], 'student_ids' => [$lucia->id, $nicolas->id],
        'content' => $sheet['content'],
        'fragments' => [
            ['student_id' => $lucia->id, 'content' => 'El tiempo extendido de Lucía viene funcionando.', 'scope' => 'everyone'],
            ['student_id' => $nicolas->id, 'content' => 'Objetivo ampliado en sistemas de ecuaciones.', 'scope' => 'psychopedagogue'],
        ],
        'actions' => collect($sheet['actions'])->map(fn ($a) => ['description' => $a['description'], 'owner_id' => $a['owner']['id'], 'due_on' => $a['due_on']])->all(),
    ];
    $this->putJson("/api/v1/psychopedagogy/sheets/{$sheetId}", $payload)->assertOk();

    $this->postJson("/api/v1/psychopedagogy/sheets/{$sheetId}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->postJson("/api/v1/psychopedagogy/sheets/{$sheetId}/confirm")->assertUnprocessable();
    $this->putJson("/api/v1/psychopedagogy/sheets/{$sheetId}", $payload)->assertUnprocessable();

    $luciaNote = Comment::withoutGlobalScopes()->where('commentable_id', $lucia->id)->sole();
    $nicolasNote = Comment::withoutGlobalScopes()->where('commentable_id', $nicolas->id)->sole();
    expect($luciaNote->content)->toBe('Reunión de profesores · 18 nov 2026 — El tiempo extendido de Lucía viene funcionando.')
        ->and($luciaNote->visible_to)->toBeNull()
        ->and($luciaNote->content)->not->toContain('Nicolás')
        ->and($nicolasNote->visible_to)->toBe(['psychopedagogue']);

    // Lucía's teacher (also present) is told; Nicolás' fragment is «solo
    // Psicopedagogía», so his teacher is not; direction was not there.
    Notification::assertSentTo($mariana, MeetingSheetFragmentNotification::class,
        fn ($n) => $n->toArray($mariana)['student_id'] === $lucia->id);
    Notification::assertNotSentTo($nico, MeetingSheetFragmentNotification::class);
    Notification::assertNotSentTo($director, MeetingSheetFragmentNotification::class);
    Notification::assertNotSentTo($psycho, MeetingSheetFragmentNotification::class);
    Notification::assertSentTo($mariana, MeetingActionAssignedNotification::class);
    Notification::assertNotSentTo($psycho, MeetingActionAssignedNotification::class);

    // The teacher sees only her student's fragment, in the file.
    Sanctum::actingAs($mariana);
    $this->getJson("/api/v1/students/{$lucia->id}/comments")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $luciaNote->id);
    $this->getJson("/api/v1/students/{$nicolas->id}/comments")->assertForbidden();
    $this->getJson("/api/v1/psychopedagogy/sheets/{$sheetId}")->assertForbidden();
    $actions = $this->getJson('/api/v1/meeting-actions/mine')->assertOk()->assertJsonCount(1, 'data')->json('data');
    expect($actions[0]['description'])->toBe('Confirmar con Lucía si el tiempo extendido alcanza')
        ->and($actions[0]['meeting']['sheet_type_name'])->toBe('Reunión de profesores');
    $this->postJson("/api/v1/meeting-actions/{$actions[0]['id']}/complete")->assertOk()->assertJsonPath('data.done', true);
    $this->getJson('/api/v1/meeting-actions/mine')->assertOk()->assertJsonCount(0, 'data');

    // Nicolás' teacher: nothing of the sheet, no note visible.
    Sanctum::actingAs($nico);
    $this->getJson("/api/v1/students/{$nicolas->id}/comments")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/meeting-actions/{$actions[0]['id']}/complete")->assertForbidden();

    // Direction: that it existed, its date, type and group — nothing else.
    Sanctum::actingAs($director);
    $row = $this->getJson('/api/v1/psychopedagogy/sheets')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect(array_keys($row))->toEqualCanonicalizing(['id', 'held_on', 'sheet_type', 'group'])
        ->and($row['group']['name'])->toBe('2°EMS-A')
        ->and(json_encode($row))->not->toContain('Lucía');
    $this->getJson("/api/v1/psychopedagogy/sheets/{$sheetId}")->assertForbidden();
    $this->postJson("/api/v1/psychopedagogy/sheets/{$sheetId}/confirm")->assertForbidden();
    expect($nicolasNote->isVisibleTo($director))->toBeFalse();
});

it('rejects a fragment for a student who was not discussed, and confirming without fragments', function () {
    ['psycho' => $psycho, 'lucia' => $lucia, 'nicolas' => $nicolas, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);
    $base = ['meeting_sheet_type_id' => $types[1]->id, 'held_on' => '2026-11-17', 'student_ids' => [$lucia->id], 'content' => 'Entrevista.'];

    $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'fragments' => [
        ['student_id' => $nicolas->id, 'content' => 'x', 'scope' => 'everyone'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['fragments.0.student_id']);
    $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'fragments' => [
        ['student_id' => $lucia->id, 'content' => 'x', 'scope' => 'anyone'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['fragments.0.scope']);

    $id = $this->postJson('/api/v1/psychopedagogy/sheets', $base)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertUnprocessable();
});

it('isolates schools', function () {
    ['school' => $school, 'psycho' => $psycho, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    $other = spaceScenario();

    [$companion, $sheet, $meeting] = Tenancy::forSchool($school, fn () => [
        TherapeuticCompanion::create(['student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['monday']]),
        MeetingSheet::create(['meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'content' => 'x']),
        PsychopedagogyMeeting::create(['kind' => 'individual_session', 'scheduled_on' => '2026-11-16', 'start_time' => '10:00', 'student_id' => $lucia->id]),
    ]);

    Sanctum::actingAs($other['psycho']);
    $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/psychopedagogy/sheets')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/psychopedagogy/sheets/{$sheet->id}")->assertNotFound();
    $this->patchJson("/api/v1/psychopedagogy/companions/{$companion->id}", ['name' => 'Y'])->assertNotFound();
    $this->postJson("/api/v1/psychopedagogy/companions/{$companion->id}/end", ['ended_on' => SchoolTime::today()->toDateString()])->assertNotFound();
    $this->postJson("/api/v1/psychopedagogy/meetings/{$meeting->id}/complete")->assertNotFound();
    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'X', 'weekly_hours' => 2, 'days' => ['monday'], 'specifications' => companionRows(),
    ])->assertUnprocessable();
    $this->postJson('/api/v1/psychopedagogy/sheets', [
        'meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'student_ids' => [$other['lucia']->id], 'content' => 'x',
    ])->assertUnprocessable()->assertJsonValidationErrors(['meeting_sheet_type_id']);
    $this->getJson('/api/v1/meeting-sheet-types')->assertOk()->assertJsonCount(3, 'data');
    $this->patchJson("/api/v1/meeting-sheet-types/{$types[0]->id}", ['name' => 'Z'])->assertNotFound();
    expect($psycho->school_id)->not->toBe($other['psycho']->school_id);
});

it('lets direction rename and add sheet types, and nobody else', function () {
    ['psycho' => $psycho, 'director' => $director, 'types' => $types] = spaceScenario();

    Sanctum::actingAs($psycho);
    $this->getJson('/api/v1/meeting-sheet-types')->assertOk()->assertJsonCount(3, 'data');
    $this->postJson('/api/v1/meeting-sheet-types', ['name' => 'Ateneo'])->assertForbidden();
    $this->patchJson("/api/v1/meeting-sheet-types/{$types[0]->id}", ['name' => 'Reunión docente'])->assertForbidden();

    Sanctum::actingAs($director);
    $this->patchJson("/api/v1/meeting-sheet-types/{$types[0]->id}", ['name' => 'Reunión docente'])
        ->assertOk()->assertJsonPath('data.name', 'Reunión docente');
    $this->postJson('/api/v1/meeting-sheet-types', ['name' => 'Ateneo clínico'])->assertCreated()->assertJsonPath('data.position', 3);
    $this->postJson('/api/v1/meeting-sheet-types', ['name' => 'Entrevista con familia'])->assertUnprocessable();
    $this->getJson('/api/v1/meeting-sheet-types')->assertOk()->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.name', 'Reunión docente');
});

it('confirms a sheet only once and never edits a confirmed one', function () {
    ['psycho' => $psycho, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);
    $payload = [
        'meeting_sheet_type_id' => $types[1]->id, 'held_on' => '2026-11-17', 'student_ids' => [$lucia->id], 'content' => 'Entrevista.',
        'fragments' => [['student_id' => $lucia->id, 'content' => 'Primero.', 'scope' => 'psychopedagogue']],
    ];
    $id = $this->postJson('/api/v1/psychopedagogy/sheets', $payload)->assertCreated()->json('data.id');

    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertUnprocessable();
    $this->putJson("/api/v1/psychopedagogy/sheets/{$id}", [...$payload, 'fragments' => [
        ['student_id' => $lucia->id, 'content' => 'Otro.', 'scope' => 'everyone'],
    ]])->assertUnprocessable();

    expect(Comment::withoutGlobalScopes()->count())->toBe(1)
        ->and(Comment::withoutGlobalScopes()->sole()->content)->toEndWith('Primero.')
        ->and(MeetingSheet::withoutGlobalScopes()->findOrFail($id)->fragments()->sole()->content)->toBe('Primero.');
});

it('does not confirm a sheet about a student removed while it was a draft', function () {
    Notification::fake();
    ['psycho' => $psycho, 'lucia' => $lucia, 'nicolas' => $nicolas, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);
    $id = $this->postJson('/api/v1/psychopedagogy/sheets', [
        'meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'student_ids' => [$lucia->id, $nicolas->id], 'content' => 'x',
        'fragments' => [
            ['student_id' => $lucia->id, 'content' => 'a', 'scope' => 'everyone'],
            ['student_id' => $nicolas->id, 'content' => 'b', 'scope' => 'everyone'],
        ],
    ])->assertCreated()->json('data.id');
    $nicolas->delete();

    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertUnprocessable();

    expect(Comment::withoutGlobalScopes()->count())->toBe(0)
        ->and(MeetingSheet::withoutGlobalScopes()->findOrFail($id)->isConfirmed())->toBeFalse();
    Notification::assertNothingSent();
});

it('pages the sheets list', function () {
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'types' => $types] = spaceScenario();
    Tenancy::useSchool($school);
    foreach (range(1, MeetingSheetController::PER_PAGE + 1) as $day) {
        MeetingSheet::query()->forceCreate([
            'school_id' => $school->id, 'meeting_sheet_type_id' => $types[0]->id, 'held_on' => now()->subDays($day)->toDateString(),
            'content' => 'x', 'created_by_id' => $psycho->id,
        ]);
    }

    foreach ([$psycho, $director] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/psychopedagogy/sheets')->assertOk()
            ->assertJsonCount(MeetingSheetController::PER_PAGE, 'data')
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/psychopedagogy/sheets?page=2')->assertOk()->assertJsonCount(1, 'data');
    }
});

it('counts only companions of enrolled students', function () {
    ['psycho' => $psycho, 'lucia' => $lucia, 'nicolas' => $nicolas] = spaceScenario();
    Sanctum::actingAs($psycho);
    foreach ([$lucia, $nicolas] as $student) {
        $this->postJson('/api/v1/psychopedagogy/companions', [
            'student_id' => $student->id, 'name' => 'AT', 'weekly_hours' => 4, 'days' => ['monday'], 'specifications' => companionRows(),
        ])->assertCreated();
    }
    $nicolas->delete();

    $this->getJson('/api/v1/psychopedagogy/overview')->assertOk()->assertJsonPath('data.active_companions', 1);
    $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()->assertJsonCount(1, 'data');
});

it('lets the companion records decide the student flag, not the student form', function () {
    ['psycho' => $psycho, 'director' => $director, 'lucia' => $lucia, 'nicolas' => $nicolas] = spaceScenario();
    Sanctum::actingAs($psycho);
    $this->postJson('/api/v1/psychopedagogy/companions', [
        'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['tuesday'], 'specifications' => companionRows(),
    ])->assertCreated();

    Sanctum::actingAs($director);
    $this->getJson("/api/students/{$lucia->id}")->assertOk()->assertJsonPath('data.therapeutic_companion_records', true);
    $this->putJson("/api/students/{$lucia->id}", ['full_name' => 'Lucía Pereyra', 'enrollment_year' => 2024, 'has_therapeutic_companion' => false])
        ->assertOk()
        ->assertJsonPath('data.has_therapeutic_companion', true);

    // Without records the form still sets it.
    $this->putJson("/api/students/{$nicolas->id}", ['full_name' => 'Nicolás Sosa', 'enrollment_year' => 2024, 'has_therapeutic_companion' => true])
        ->assertOk()
        ->assertJsonPath('data.has_therapeutic_companion', true)
        ->assertJsonPath('data.therapeutic_companion_records', false);
});

it('says why a confirmation is rejected, in Spanish and with a stable reason', function () {
    ['psycho' => $psycho, 'lucia' => $lucia, 'nicolas' => $nicolas, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);
    $base = ['meeting_sheet_type_id' => $types[1]->id, 'held_on' => '2026-11-17', 'student_ids' => [$lucia->id], 'content' => 'Entrevista.'];

    $empty = $this->postJson('/api/v1/psychopedagogy/sheets', $base)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/psychopedagogy/sheets/{$empty}/confirm")->assertUnprocessable()
        ->assertJsonPath('reason', 'no_fragments')
        ->assertJsonPath('message', 'Escribí al menos un fragmento antes de confirmar.');

    $payload = [...$base, 'fragments' => [['student_id' => $lucia->id, 'content' => 'x', 'scope' => 'psychopedagogue']]];
    $id = $this->postJson('/api/v1/psychopedagogy/sheets', $payload)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertOk();
    $this->postJson("/api/v1/psychopedagogy/sheets/{$id}/confirm")->assertUnprocessable()
        ->assertJsonPath('reason', 'already_confirmed')
        ->assertJsonPath('message', 'Esta planilla ya se confirmó.');
    $this->putJson("/api/v1/psychopedagogy/sheets/{$id}", $payload)->assertUnprocessable()
        ->assertJsonPath('reason', 'already_confirmed');

    $removed = $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'student_ids' => [$nicolas->id],
        'fragments' => [['student_id' => $nicolas->id, 'content' => 'x', 'scope' => 'everyone']]])->assertCreated()->json('data.id');
    $nicolas->delete();
    $this->postJson("/api/v1/psychopedagogy/sheets/{$removed}/confirm")->assertUnprocessable()
        ->assertJsonPath('reason', 'student_removed');
});

it('rejects people and students of another school in meetings and sheets', function () {
    ['psycho' => $psycho, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    $other = spaceScenario();
    Sanctum::actingAs($psycho);

    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $types[0]->id, 'scheduled_on' => '2026-11-18', 'start_time' => '14:00',
        'attendee_ids' => [$psycho->id, $other['mariana']->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['attendee_ids.1']);
    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'individual_session', 'scheduled_on' => '2026-11-18', 'start_time' => '14:00', 'student_id' => $other['lucia']->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['student_id']);

    $base = ['meeting_sheet_type_id' => $types[0]->id, 'held_on' => '2026-11-18', 'content' => 'x'];
    $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'student_ids' => [$lucia->id, $other['lucia']->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['student_ids.1']);
    $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'student_ids' => [$lucia->id], 'attendee_ids' => [$other['psycho']->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['attendee_ids.0']);
    $this->postJson('/api/v1/psychopedagogy/sheets', [...$base, 'student_ids' => [$lucia->id], 'actions' => [
        ['description' => 'Llamar a la familia', 'owner_id' => $other['mariana']->id, 'due_on' => '2026-11-27'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['actions.0.owner_id']);
    expect(MeetingSheet::withoutGlobalScopes()->count())->toBe(0)
        ->and(PsychopedagogyMeeting::withoutGlobalScopes()->count())->toBe(0);
});

it('writes server-side dates as the app shows them', function () {
    expect(SchoolTime::shortDate(CarbonImmutable::parse('2026-11-20')))->toBe('20 nov 2026')
        ->and(SchoolTime::shortDate(CarbonImmutable::parse('2026-09-05')))->toBe('05 sept 2026');
});

/**
 * Screen 10 → screen 21 (ClickUp 1dfd3mc56kp, P21-DEC-01): «si te citaron a
 * una reunión, te llega por calendario y por notificación».
 */
function meetingFeed(string $day = '2026-12-10'): string
{
    return '/api/v1/calendar?'.http_build_query(['from' => $day, 'to' => $day, 'types' => ['meeting']]);
}

it('puts a scheduled meeting in the calendar of whoever scheduled it and of each person cited, with one notice each', function () {
    Notification::fake();
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $mariana, 'nico' => $nico, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);

    $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $types[2]->id, 'scheduled_on' => '2026-12-10', 'start_time' => '15:30',
        'student_id' => $lucia->id, 'attendee_ids' => [$psycho->id, $mariana->id],
    ])->assertCreated();

    $event = CalendarEvent::withoutGlobalScopes()->sole();
    expect($event->type)->toBe('meeting')
        ->and($event->title)->toBe('Reunión con equipo tratante')
        ->and($event->created_by_id)->toBe($psycho->id)
        ->and($event->student_id)->toBe($lucia->id)
        ->and($event->description)->toBeNull();
    Notification::assertSentTo($mariana, CalendarEventInvitedNotification::class, function ($notification, $channels, $notifiable) use ($event, $psycho) {
        $data = $notification->toArray($notifiable);

        return $data['calendar_event_id'] === $event->id && $data['event_type'] === 'meeting'
            && $data['title'] === 'Reunión con equipo tratante' && $data['date'] === '2026-12-10' && $data['time'] === '15:30'
            && $data['invited_by_id'] === $psycho->id && ! str_contains(json_encode($data), 'Lucía');
    });
    Notification::assertNotSentTo([$psycho, $director, $nico], CalendarEventInvitedNotification::class);

    foreach ([$psycho, $mariana] as $participant) {
        Sanctum::actingAs($participant);
        $items = $this->getJson(meetingFeed())->assertOk()->json('data');
        expect($items)->toHaveCount(1)
            ->and($items[0]['title'])->toBe('Reunión con equipo tratante')
            ->and($items[0]['time'])->toBe('15:30')
            ->and($items[0]['shared']['kind'])->toBe('meeting')
            ->and($items[0]['shared']['student']['name'])->toBe('Lucía Pereyra')
            ->and(array_column($items[0]['shared']['participants'], 'name'))->toBe(['Laura Ferrando', 'Mariana López']);
    }

    // Not cited: for them it does not exist (screen 21 red line), Direction included.
    foreach ([$director, $nico] as $outsider) {
        Sanctum::actingAs($outsider);
        expect($this->getJson(meetingFeed())->assertOk()->json('data'))->toBe([]);
        $this->deleteJson("/api/v1/calendar-events/{$event->id}/participation")->assertNotFound();
    }

    // It is edited only from the agenda, never as a personal event.
    Sanctum::actingAs($psycho);
    $this->patchJson("/api/v1/personal-events/{$event->id}", ['title' => 'Otra cosa'])->assertForbidden();
    $this->deleteJson("/api/v1/personal-events/{$event->id}")->assertForbidden();
    expect($event->fresh()->title)->toBe('Reunión con equipo tratante');
});

it('keeps the meeting event in step with the agenda, notifying only the people added and respecting who left it', function () {
    Notification::fake();
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $mariana, 'nico' => $nico, 'lucia' => $lucia, 'types' => $types] = spaceScenario();
    Sanctum::actingAs($psycho);

    $meetingId = $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $types[0]->id, 'scheduled_on' => '2026-12-10', 'start_time' => '14:00',
        'attendee_ids' => [$mariana->id, $nico->id],
    ])->assertCreated()->json('data.id');
    $event = CalendarEvent::withoutGlobalScopes()->sole();

    // Mariana takes it out of her calendar.
    Sanctum::actingAs($mariana);
    $this->deleteJson("/api/v1/calendar-events/{$event->id}/participation")->assertNoContent();

    // Psychopedagogy moves it, turns it into an individual session, drops Nico and cites Direction.
    Sanctum::actingAs($psycho);
    $this->putJson("/api/v1/psychopedagogy/meetings/{$meetingId}", [
        'kind' => 'individual_session', 'scheduled_on' => '2026-12-11', 'start_time' => '09:15',
        'student_id' => $lucia->id, 'attendee_ids' => [$mariana->id, $director->id],
    ])->assertOk();

    expect(CalendarEvent::withoutGlobalScopes()->count())->toBe(1);
    $event->refresh();
    expect($event->title)->toBe('Sesión individual')
        ->and($event->student_id)->toBe($lucia->id);
    Notification::assertSentToTimes($mariana, CalendarEventInvitedNotification::class, 1);
    Notification::assertSentToTimes($nico, CalendarEventInvitedNotification::class, 1);
    Notification::assertSentToTimes($director, CalendarEventInvitedNotification::class, 1);

    Sanctum::actingAs($psycho);
    $items = $this->getJson(meetingFeed('2026-12-11'))->assertOk()->json('data');
    expect($items)->toHaveCount(1)
        ->and($items[0]['time'])->toBe('09:15')
        ->and(array_column($items[0]['shared']['participants'], 'name'))->toBe(['Laura Ferrando', 'Adriana Ruiz']);

    // Mariana is still cited but had left: an unrelated edit does not put it back.
    Sanctum::actingAs($mariana);
    expect($this->getJson(meetingFeed('2026-12-11'))->assertOk()->json('data'))->toBe([]);
    Sanctum::actingAs($nico);
    expect($this->getJson(meetingFeed('2026-12-11'))->assertOk()->json('data'))->toBe([]);
});

it('links a meeting scheduled before the calendar link existed on its next edit', function () {
    Notification::fake();
    ['school' => $school, 'psycho' => $psycho, 'mariana' => $mariana, 'lucia' => $lucia] = spaceScenario();
    $meeting = Tenancy::forSchool($school, function () use ($psycho, $mariana, $lucia) {
        $meeting = PsychopedagogyMeeting::create([
            'kind' => 'individual_session', 'scheduled_on' => '2026-12-10', 'start_time' => '10:00',
            'student_id' => $lucia->id, 'created_by_id' => $psycho->id,
        ]);
        $meeting->attendees()->sync([$mariana->id]);

        return $meeting;
    });
    expect(CalendarEvent::withoutGlobalScopes()->count())->toBe(0);

    Sanctum::actingAs($psycho);
    $this->putJson("/api/v1/psychopedagogy/meetings/{$meeting->id}", [
        'kind' => 'individual_session', 'scheduled_on' => '2026-12-10', 'start_time' => '10:00',
        'student_id' => $lucia->id, 'attendee_ids' => [$mariana->id],
    ])->assertOk();

    expect($meeting->fresh()->calendar_event_id)->not->toBeNull();
    Notification::assertSentToTimes($mariana, CalendarEventInvitedNotification::class, 1);
    Sanctum::actingAs($mariana);
    expect($this->getJson(meetingFeed())->assertOk()->json('data'))->toHaveCount(1);
});

/**
 * «Espacio de psicopedagogía», delivery 2 (ClickUp 1dfd3mc4bge): the
 * companion's role rows (subject, moment, what the companion does — the
 * latter never for direction) and editing / cancelling a scheduled meeting
 * with «Cambió…», «Se canceló…» and «Te sacaron de…», none naming the student.
 */
function scheduleMeeting(array $scenario, array $attendeeIds, array $overrides = []): int
{
    Sanctum::actingAs($scenario['psycho']);

    return test()->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $scenario['types'][2]->id, 'scheduled_on' => '2026-12-10',
        'start_time' => '15:30', 'student_id' => $scenario['lucia']->id, 'attendee_ids' => $attendeeIds, ...$overrides,
    ])->assertCreated()->json('data.id');
}

function meetingPayload(array $scenario, array $attendeeIds, array $overrides = []): array
{
    return [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $scenario['types'][2]->id, 'scheduled_on' => '2026-12-10',
        'start_time' => '15:30', 'student_id' => $scenario['lucia']->id, 'attendee_ids' => $attendeeIds, ...$overrides,
    ];
}

it('validates the companion role rows', function () {
    ['psycho' => $psycho, 'lucia' => $lucia] = $scenario = spaceScenario();
    $foreignSubject = Subject::factory()->create(['school_id' => spaceScenario()['school']->id]);
    $removedSubject = Subject::factory()->create(['school_id' => $scenario['school']->id]);
    $removedSubject->delete();
    Sanctum::actingAs($psycho);
    $base = ['student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['monday']];

    // At least one row.
    $this->postJson('/api/v1/psychopedagogy/companions', $base)
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications']);
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications']);
    // What the companion does is mandatory; the moment and subject are not.
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => [['subject_id' => null, 'moment' => 'Recreos', 'activity' => '  ']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0.activity']);
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => [['subject_id' => null, 'activity' => str_repeat('a', 501)]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0.activity']);
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => [['subject_id' => null, 'moment' => str_repeat('a', 161), 'activity' => 'x']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0.moment']);
    // «Todas» is an explicit null, never a missing key.
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => [['activity' => 'x']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0.subject_id']);
    // A subject of another school, or a removed one.
    foreach ([$foreignSubject, $removedSubject] as $subject) {
        $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => companionRows('x', $subject->id)])
            ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0.subject_id']);
    }
    // Unknown keys and the old free-text role are refused.
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => [['subject_id' => null, 'activity' => 'x', 'reason' => 'y']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications.0']);
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => companionRows(), 'role' => 'Apoyo'])
        ->assertUnprocessable()->assertJsonValidationErrors(['role']);
    $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => array_fill(0, 21, ['subject_id' => null, 'activity' => 'x'])])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications']);

    $id = $this->postJson('/api/v1/psychopedagogy/companions', [...$base, 'specifications' => companionRows()])->assertCreated()->json('data.id');
    // On edit, the rows are optional, but never emptied.
    $this->patchJson("/api/v1/psychopedagogy/companions/{$id}", ['specifications' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['specifications']);
    expect(TherapeuticCompanion::withoutGlobalScopes()->findOrFail($id)->specifications()->withoutGlobalScopes()->count())->toBe(1);
});

it('lets only psychopedagogy of the same school write the role rows', function () {
    $scenario = spaceScenario();
    ['school' => $school, 'psycho' => $psycho, 'director' => $director, 'mariana' => $teacher, 'lucia' => $lucia] = $scenario;
    $other = spaceScenario();
    $companion = Tenancy::forSchool($school, function () use ($lucia) {
        $companion = TherapeuticCompanion::create(['student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6, 'days' => ['monday']]);
        $companion->specifications()->create(['subject_id' => null, 'activity' => 'Apoyo en el aula', 'position' => 0]);

        return $companion;
    });
    $rows = ['specifications' => companionRows('Otra cosa')];

    foreach ([$teacher, $director] as $user) {
        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/psychopedagogy/companions/{$companion->id}", $rows)->assertForbidden();
        $this->postJson('/api/v1/psychopedagogy/companions', [
            'student_id' => $lucia->id, 'name' => 'X', 'weekly_hours' => 2, 'days' => ['monday'], ...$rows,
        ])->assertForbidden();
    }
    Sanctum::actingAs($other['psycho']);
    $this->patchJson("/api/v1/psychopedagogy/companions/{$companion->id}", $rows)->assertNotFound();

    Sanctum::actingAs($psycho);
    $this->getJson('/api/v1/psychopedagogy/companions')->assertOk()
        ->assertJsonPath('data.0.specifications.0.activity', 'Apoyo en el aula');
    // The other school's psychopedagogy never sees them in a file either.
    Sanctum::actingAs($other['psycho']);
    $this->getJson("/api/v1/students/{$lucia->id}/tracking")->assertNotFound();
});

it('moves the old free-text role into one row «Todas» with an empty moment', function () {
    ['school' => $school, 'lucia' => $lucia, 'nicolas' => $nicolas] = spaceScenario();
    $migration = require database_path('migrations/2026_12_01_000001_create_therapeutic_companion_specifications_table.php');
    $migration->down();

    $now = now();
    $withRole = DB::table('therapeutic_companions')->insertGetId([
        'school_id' => $school->id, 'student_id' => $lucia->id, 'name' => 'Romina Silva', 'weekly_hours' => 6,
        'days' => json_encode(['monday']), 'role' => 'Apoyo en el aula', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $withoutRole = DB::table('therapeutic_companions')->insertGetId([
        'school_id' => $school->id, 'student_id' => $nicolas->id, 'name' => 'Diego Núñez', 'weekly_hours' => 4,
        'days' => json_encode(['friday']), 'role' => null, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $migration->up();

    $rows = DB::table('therapeutic_companion_specifications')->get();
    expect($rows)->toHaveCount(1)
        ->and((array) $rows[0])->toMatchArray([
            'school_id' => $school->id, 'therapeutic_companion_id' => $withRole,
            'subject_id' => null, 'moment' => null, 'activity' => 'Apoyo en el aula', 'position' => 0,
        ])
        ->and(DB::table('therapeutic_companions')->where('id', $withoutRole)->exists())->toBeTrue()
        ->and(Schema::hasColumn('therapeutic_companions', 'role'))->toBeFalse();
});

it('cancels a scheduled meeting: it stays as cancelled, leaves every calendar and tells the others without naming the student', function () {
    Notification::fake();
    $scenario = spaceScenario();
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $mariana, 'nico' => $nico] = $scenario;
    $colleague = User::factory()->forSchool($scenario['school'])->psychopedagogue()->create(['name' => 'Galia Pérez']);
    $id = scheduleMeeting($scenario, [$mariana->id, $colleague->id]);
    $eventId = PsychopedagogyMeeting::withoutGlobalScopes()->findOrFail($id)->calendar_event_id;

    // Nobody but psychopedagogy cancels.
    foreach ([$mariana, $nico, $director] as $user) {
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/cancel")->assertForbidden();
    }
    // Another school's psychopedagogy does not even find it.
    Sanctum::actingAs(spaceScenario()['psycho']);
    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/cancel")->assertNotFound();

    // A colleague of the team cancels it: the creator is told too.
    Sanctum::actingAs($colleague);
    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $meeting = PsychopedagogyMeeting::withoutGlobalScopes()->findOrFail($id);
    expect($meeting->cancelled_by_id)->toBe($colleague->id)
        ->and($meeting->cancelled_at)->not->toBeNull()
        ->and($meeting->calendar_event_id)->toBeNull()
        ->and(CalendarEvent::withoutGlobalScopes()->find($eventId))->toBeNull();
    foreach ([$psycho, $mariana] as $participant) {
        Notification::assertSentToTimes($participant, CalendarEventCancelledNotification::class, 1);
        Notification::assertSentTo($participant, CalendarEventCancelledNotification::class, function ($notification, $channels, $notifiable) use ($colleague) {
            $data = $notification->toArray($notifiable);

            return $data['event_type'] === 'meeting' && $data['title'] === 'Reunión con equipo tratante'
                && $data['date'] === '2026-12-10' && $data['time'] === '15:30'
                && $data['cancelled_by_id'] === $colleague->id
                && ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Lucía')
                && ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Pereyra');
        });
    }
    Notification::assertNotSentTo([$colleague, $director, $nico], CalendarEventCancelledNotification::class);

    // Gone from the calendars; still in the agenda, as cancelled.
    Sanctum::actingAs($mariana);
    expect($this->getJson(meetingFeed())->assertOk()->json('data'))->toBe([]);
    Sanctum::actingAs($psycho);
    $this->getJson('/api/v1/psychopedagogy/meetings?week=2026-12-10')->assertOk()
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.status', 'cancelled');
    // It no longer counts in the team's workload.
    $this->getJson('/api/v1/psychopedagogy/overview?week=2026-12-10')->assertOk()
        ->assertJsonPath('data.meetings_this_week', 0);

    // Not twice, never edited nor completed afterwards.
    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/cancel")->assertUnprocessable();
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$mariana->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/complete")->assertUnprocessable();
    expect(CalendarEvent::withoutGlobalScopes()->count())->toBe(0);
});

it('does not cancel a meeting that already happened', function () {
    Notification::fake();
    $scenario = spaceScenario();
    $id = scheduleMeeting($scenario, [$scenario['mariana']->id]);
    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/complete")->assertOk();

    $this->postJson("/api/v1/psychopedagogy/meetings/{$id}/cancel")->assertUnprocessable();
    expect(PsychopedagogyMeeting::withoutGlobalScopes()->findOrFail($id)->status->value)->toBe('done');
    Notification::assertNotSentTo($scenario['mariana'], CalendarEventCancelledNotification::class);
});

it('edits a meeting: «Cambió…» to who stays, «Te sacaron de…» to who is taken out, never naming the student', function () {
    Notification::fake();
    $scenario = spaceScenario();
    ['psycho' => $psycho, 'director' => $director, 'mariana' => $mariana, 'nico' => $nico] = $scenario;
    $id = scheduleMeeting($scenario, [$psycho->id, $mariana->id, $nico->id]);

    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$psycho->id, $mariana->id, $director->id], [
        'scheduled_on' => '2026-12-11', 'start_time' => '09:00',
    ]))->assertOk()->assertJsonPath('data.scheduled_on', '2026-12-11');

    $noStudent = fn (array $data): bool => ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Lucía')
        && ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Pereyra');

    // Nico, taken out: what he knew (the old date), who took him out.
    Notification::assertSentToTimes($nico, CalendarEventUninvitedNotification::class, 1);
    Notification::assertSentTo($nico, CalendarEventUninvitedNotification::class, function ($notification, $channels, $notifiable) use ($psycho, $noStudent) {
        $data = $notification->toArray($notifiable);

        return $data['type'] === 'calendar_event_uninvited' && $data['event_type'] === 'meeting'
            && $data['title'] === 'Reunión con equipo tratante' && $data['date'] === '2026-12-10' && $data['time'] === '15:30'
            && $data['removed_by_id'] === $psycho->id && $noStudent($data);
    });
    Notification::assertNotSentTo($nico, CalendarEventRescheduledNotification::class);
    // Mariana stays: the new date.
    Notification::assertSentTo($mariana, CalendarEventRescheduledNotification::class, function ($notification, $channels, $notifiable) use ($noStudent) {
        $data = $notification->toArray($notifiable);

        return $data['date'] === '2026-12-11' && $data['time'] === '09:00' && $noStudent($data);
    });
    Notification::assertNotSentTo($mariana, CalendarEventUninvitedNotification::class);
    // Whoever changed it is told nothing; Direction, just added, gets the invitation only.
    Notification::assertNotSentTo($psycho, CalendarEventRescheduledNotification::class);
    Notification::assertNotSentTo($psycho, CalendarEventUninvitedNotification::class);
    Notification::assertNotSentTo($director, CalendarEventRescheduledNotification::class);

    Sanctum::actingAs($nico);
    expect($this->getJson(meetingFeed('2026-12-11'))->assertOk()->json('data'))->toBe([]);
    // Invitees still see the student's name in the meeting in their calendar.
    Sanctum::actingAs($mariana);
    $this->getJson(meetingFeed('2026-12-11'))->assertOk()
        ->assertJsonPath('data.0.shared.student.name', 'Lucía Pereyra');
});

it('tells who stays «Cambió…» when the type or the student changes, never naming the student, and nothing on an unchanged save', function () {
    Notification::fake();
    $scenario = spaceScenario();
    ['psycho' => $psycho, 'mariana' => $mariana, 'nicolas' => $nicolas, 'types' => $types] = $scenario;
    $id = scheduleMeeting($scenario, [$psycho->id, $mariana->id]);
    $names = ['Lucía', 'Pereyra', $nicolas->full_name];
    $noStudent = function (array $data) use ($names): bool {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        foreach ($names as $name) {
            if (str_contains($json, $name)) {
                return false;
            }
        }

        return true;
    };

    // Saved again as it was: no notice.
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$psycho->id, $mariana->id]))->assertOk();
    Notification::assertNotSentTo($mariana, CalendarEventRescheduledNotification::class);

    // A new type, same day and time (Eitán, 03/12).
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$psycho->id, $mariana->id], [
        'meeting_sheet_type_id' => $types[1]->id,
    ]))->assertOk();
    Notification::assertSentToTimes($mariana, CalendarEventRescheduledNotification::class, 1);
    Notification::assertSentTo($mariana, CalendarEventRescheduledNotification::class, function ($notification, $channels, $notifiable) use ($types, $noStudent) {
        $data = $notification->toArray($notifiable);

        return $data['title'] === $types[1]->name && $data['date'] === '2026-12-10' && $data['time'] === '15:30' && $noStudent($data);
    });

    // Another student: again «Cambió…», with no student's name.
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$psycho->id, $mariana->id], [
        'meeting_sheet_type_id' => $types[1]->id, 'student_id' => $nicolas->id,
    ]))->assertOk();
    Notification::assertSentToTimes($mariana, CalendarEventRescheduledNotification::class, 2);
    Notification::assertSentTo($mariana, CalendarEventRescheduledNotification::class, fn ($notification, $channels, $notifiable) => $noStudent($notification->toArray($notifiable)));
    // Whoever changed it is told nothing.
    Notification::assertNotSentTo($psycho, CalendarEventRescheduledNotification::class);
});

it('lists the «Te sacaron de…» notice in the notifications of whoever was taken out', function () {
    $scenario = spaceScenario();
    ['mariana' => $mariana, 'nico' => $nico] = $scenario;
    $id = scheduleMeeting($scenario, [$mariana->id, $nico->id]);
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$mariana->id]))->assertOk();

    Sanctum::actingAs($nico);
    $notices = $this->getJson('/api/v1/notifications')->assertOk()->json('data');
    $removed = collect($notices)->firstWhere('data.type', 'calendar_event_uninvited');
    expect($removed)->not->toBeNull()
        ->and($removed['data']['removed_by_name'])->toBe('Laura Ferrando')
        ->and(json_encode($removed, JSON_UNESCAPED_UNICODE))->not->toContain('Lucía');
});

it('refuses editing a meeting to a role without permission, another school or invalid input', function () {
    Notification::fake();
    $scenario = spaceScenario();
    ['mariana' => $mariana, 'director' => $director] = $scenario;
    $id = scheduleMeeting($scenario, [$mariana->id]);

    foreach ([$mariana, $director] as $user) {
        Sanctum::actingAs($user);
        $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, []))->assertForbidden();
    }
    Sanctum::actingAs(spaceScenario()['psycho']);
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, []))->assertNotFound();

    Sanctum::actingAs($scenario['psycho']);
    $this->putJson("/api/v1/psychopedagogy/meetings/{$id}", meetingPayload($scenario, [$mariana->id], ['start_time' => '25:99', 'scheduled_on' => 'mañana']))
        ->assertUnprocessable()->assertJsonValidationErrors(['start_time', 'scheduled_on']);
    expect(PsychopedagogyMeeting::withoutGlobalScopes()->findOrFail($id)->start_time)->toBe('15:30');
    Notification::assertNotSentTo($mariana, CalendarEventUninvitedNotification::class);
});
