<?php

use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\MeetingSheetType;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\CalendarEventInvitedNotification;
use App\Notifications\CalendarEventRescheduledNotification;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * Calendar, delivery 2 (screen 21, PA-124, ClickUp 1dfd3mc56kp): «Seguir» a
 * class or an assessment adds it to one's own calendar without widening
 * access, and moving a shared event tells its participants «Cambió…».
 */

/**
 * @return array{school: School, teacher: User, group: Group, subject: Subject, class: ClassSession}
 */
function followScenario(): array
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id, 'name' => '5°A']);
    $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    leadGroup($group, $teacher, $subject);
    $class = ClassSession::factory()->create([
        'group_id' => $group->id, 'subject_id' => $subject->id, 'date' => '2026-12-15', 'start_time' => '10:15',
        'duration_minutes' => 45, 'title' => 'Fracciones equivalentes',
    ]);

    return compact('school', 'teacher', 'group', 'subject', 'class');
}

function followFeed(array $types): string
{
    return '/api/v1/calendar?'.http_build_query(['from' => '2026-12-01', 'to' => '2026-12-31', 'types' => $types]);
}

it('adds a class to the calendar of the school-wide role that follows it, until it stops following', function (string $role) {
    ['school' => $school, 'class' => $class] = followScenario();
    $user = User::factory()->forSchool($school)->{$role}()->create();
    Sanctum::actingAs($user);

    expect($this->getJson(followFeed(['class']))->assertOk()->json('data'))->toBe([])
        ->and($this->getJson("/api/v1/class-sessions/{$class->id}")->assertOk()->json('data.followed'))->toBeFalse();

    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk()->assertJsonPath('data.followed', true);
    // Following twice keeps one row.
    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk();

    $items = $this->getJson(followFeed(['class']))->assertOk()->json('data');
    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'type' => 'class', 'id' => $class->id, 'time' => '10:15', 'title' => 'Matemática',
            'followed' => true, 'can_edit' => false,
        ])
        ->and($this->getJson("/api/v1/class-sessions/{$class->id}")->assertOk()->json('data.followed'))->toBeTrue();

    $this->deleteJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk()->assertJsonPath('data.followed', false);
    expect($this->getJson(followFeed(['class']))->assertOk()->json('data'))->toBe([]);
})->with(['psychopedagogue', 'director']);

it('shows a followed own class once, marked as followed', function () {
    ['teacher' => $teacher, 'class' => $class] = followScenario();
    Sanctum::actingAs($teacher);

    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk();

    $items = $this->getJson(followFeed(['class']))->assertOk()->json('data');
    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['id' => $class->id, 'followed' => true, 'can_edit' => true]);
});

it('does not let a teacher follow a class they cannot open (403) nor one of another school (404)', function () {
    ['school' => $school, 'group' => $group, 'class' => $class] = followScenario();
    // Teaches the group, another subject: the class is not theirs to open.
    $colleague = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($group, $colleague);
    $outsider = User::factory()->forSchool(School::factory()->create())->director()->create();

    Sanctum::actingAs($colleague);
    $this->getJson("/api/v1/class-sessions/{$class->id}")->assertForbidden();
    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertForbidden();
    $this->deleteJson("/api/v1/class-sessions/{$class->id}/follow")->assertForbidden();

    Sanctum::actingAs($outsider);
    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertNotFound();

    $this->app['auth']->forgetGuards();
    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertUnauthorized();
});

it('takes a followed class out of the calendar once its follower can no longer open it', function () {
    ['school' => $school, 'group' => $group, 'subject' => $subject, 'class' => $class] = followScenario();
    $other = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($group, $other, $subject);
    Sanctum::actingAs($other);
    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk();

    $group->teachers()->detach($other->id);

    expect($this->getJson(followFeed(['class']))->assertOk()->json('data'))->toBe([]);
});

it('lets a teacher follow an assessment of their group listed in «Evaluaciones», never one of a group they do not see', function () {
    ['school' => $school, 'teacher' => $teacher, 'group' => $group] = followScenario();
    $colleague = User::factory()->forSchool($school)->teacher()->create();
    $subject = leadGroup($group, $colleague);
    $theirs = Assessment::factory()->create([
        'group_id' => $group->id, 'subject_id' => $subject->id, 'teacher_id' => $colleague->id,
        'administered_at' => '2026-12-10', 'purpose' => 'Escrito de integración', 'type' => 'written',
    ]);
    $elsewhere = Assessment::factory()->create([
        'group_id' => Group::factory()->create(['school_id' => $school->id])->id,
        'teacher_id' => User::factory()->forSchool($school)->teacher()->create()->id,
        'administered_at' => '2026-12-11',
    ]);
    $otherSchool = Assessment::factory()->create(['school_id' => School::factory()->create()->id]);

    Sanctum::actingAs($teacher);
    expect($this->getJson(followFeed(['assessment']))->assertOk()->json('data'))->toBe([])
        ->and($this->getJson("/api/v1/groups/{$group->id}/assessments")->assertOk()->json('data.0.followed'))->toBeFalse();

    $this->putJson("/api/v1/assessments/{$theirs->id}/follow")->assertOk();
    $this->putJson("/api/v1/assessments/{$elsewhere->id}/follow")->assertForbidden();
    $this->putJson("/api/v1/assessments/{$otherSchool->id}/follow")->assertNotFound();

    $items = $this->getJson(followFeed(['assessment']))->assertOk()->json('data');
    expect(array_column($items, 'id'))->toBe([$theirs->id])
        ->and($items[0])->toMatchArray(['title' => 'Escrito de integración', 'followed' => true, 'can_edit' => false])
        ->and($items[0])->not->toHaveKey('score')
        ->and($this->getJson("/api/v1/groups/{$group->id}/assessments")->assertOk()->json('data.0.followed'))->toBeTrue();

    $this->deleteJson("/api/v1/assessments/{$theirs->id}/follow")->assertOk();
    expect($this->getJson(followFeed(['assessment']))->assertOk()->json('data'))->toBe([]);
});

it('marks a followed assessment for school-wide roles, who already see them all', function () {
    ['school' => $school, 'teacher' => $teacher, 'group' => $group, 'subject' => $subject] = followScenario();
    $assessment = Assessment::factory()->create([
        'group_id' => $group->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'administered_at' => '2026-12-10',
    ]);
    Sanctum::actingAs(User::factory()->forSchool($school)->psychopedagogue()->create());

    $this->putJson("/api/v1/assessments/{$assessment->id}/follow")->assertOk();

    $items = $this->getJson(followFeed(['assessment']))->assertOk()->json('data');
    expect($items)->toHaveCount(1)->and($items[0]['followed'])->toBeTrue();
});

it('tells each participant «Cambió…» when the date or time of a shared event changes, without the student', function () {
    Notification::fake();
    $school = School::factory()->create();
    $owner = User::factory()->forSchool($school)->psychopedagogue()->create(['name' => 'Laura Ferrando']);
    $invitee = User::factory()->forSchool($school)->teacher()->create();
    $student = Student::factory()->create(['school_id' => $school->id, 'full_name' => 'Lucía Pereyra']);
    Sanctum::actingAs($owner);
    $id = $this->postJson('/api/v1/personal-events', [
        'title' => 'Coordinar salida', 'date' => '2026-12-15', 'time' => '10:30',
        'student_id' => $student->id, 'invitee_ids' => [$invitee->id],
    ])->assertCreated()->json('data.id');

    // Place and detail: no notice.
    $this->patchJson("/api/v1/personal-events/{$id}", ['location' => 'Biblioteca', 'description' => 'Otra cosa'])->assertOk();
    Notification::assertNotSentTo($invitee, CalendarEventRescheduledNotification::class);

    // New time, and a colleague added in the same edit: only the one already in it gets «Cambió…».
    $late = User::factory()->forSchool($school)->teacher()->create();
    $this->patchJson("/api/v1/personal-events/{$id}", ['time' => '11:45', 'invitee_ids' => [$invitee->id, $late->id]])->assertOk();
    Notification::assertSentToTimes($invitee, CalendarEventRescheduledNotification::class, 1);
    Notification::assertSentTo($invitee, CalendarEventRescheduledNotification::class, function ($notification, $channels, $notifiable) use ($id, $owner) {
        $data = $notification->toArray($notifiable);

        return $data['type'] === 'calendar_event_rescheduled' && $data['calendar_event_id'] === $id
            && $data['title'] === 'Coordinar salida' && $data['date'] === '2026-12-15' && $data['time'] === '11:45'
            && $data['changed_by_id'] === $owner->id && ! str_contains(json_encode($data), 'Lucía');
    });
    Notification::assertSentTo($late, CalendarEventInvitedNotification::class);
    Notification::assertNotSentTo([$owner, $late], CalendarEventRescheduledNotification::class);

    // New date, now a whole-day event: both invitees.
    $this->patchJson("/api/v1/personal-events/{$id}", ['date' => '2026-12-18', 'time' => null])->assertOk();
    Notification::assertSentToTimes($invitee, CalendarEventRescheduledNotification::class, 2);
    Notification::assertSentTo($late, CalendarEventRescheduledNotification::class, fn ($notification, $channels, $notifiable) => $notification->toArray($notifiable)['date'] === '2026-12-18'
        && $notification->toArray($notifiable)['time'] === null);

    // A rejected edit (invalid input) notifies nobody.
    $this->patchJson("/api/v1/personal-events/{$id}", ['date' => 'mañana'])->assertUnprocessable();
    Notification::assertSentToTimes($invitee, CalendarEventRescheduledNotification::class, 2);
});

it('lists the «Cambió…» notice on the notifications screen', function () {
    $school = School::factory()->create();
    $owner = User::factory()->forSchool($school)->teacher()->create();
    $invitee = User::factory()->forSchool($school)->teacher()->create();
    Sanctum::actingAs($owner);
    $id = $this->postJson('/api/v1/personal-events', [
        'title' => 'Coordinar salida', 'date' => '2026-12-15', 'time' => '10:30', 'invitee_ids' => [$invitee->id],
    ])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/personal-events/{$id}", ['date' => '2026-12-16'])->assertOk();

    Sanctum::actingAs($invitee);
    $notices = collect($this->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('data');
    expect($notices->pluck('type')->sort()->values()->all())->toBe(['calendar_event_invited', 'calendar_event_rescheduled'])
        ->and($notices->firstWhere('type', 'calendar_event_rescheduled'))->toMatchArray(['date' => '2026-12-16', 'time' => '10:30']);
});

it('tells the people cited to a screen 10 meeting when it moves, not whoever moved it', function () {
    Notification::fake();
    $school = School::factory()->create();
    $psycho = User::factory()->forSchool($school)->psychopedagogue()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $type = MeetingSheetType::withoutGlobalScopes()->where('school_id', $school->id)->orderBy('position')->first();
    Sanctum::actingAs($psycho);

    $meetingId = $this->postJson('/api/v1/psychopedagogy/meetings', [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $type->id, 'scheduled_on' => '2026-12-10', 'start_time' => '14:00',
        'attendee_ids' => [$psycho->id, $teacher->id],
    ])->assertCreated()->json('data.id');
    $event = CalendarEvent::withoutGlobalScopes()->sole();

    $this->putJson("/api/v1/psychopedagogy/meetings/{$meetingId}", [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $type->id, 'scheduled_on' => '2026-12-10', 'start_time' => '14:00',
        'attendee_ids' => [$psycho->id, $teacher->id],
    ])->assertOk();
    Notification::assertNotSentTo($teacher, CalendarEventRescheduledNotification::class);

    $this->putJson("/api/v1/psychopedagogy/meetings/{$meetingId}", [
        'kind' => 'meeting', 'meeting_sheet_type_id' => $type->id, 'scheduled_on' => '2026-12-11', 'start_time' => '14:00',
        'attendee_ids' => [$psycho->id, $teacher->id],
    ])->assertOk();
    Notification::assertSentTo($teacher, CalendarEventRescheduledNotification::class, fn ($notification, $channels, $notifiable) => $notification->toArray($notifiable)['calendar_event_id'] === $event->id
        && $notification->toArray($notifiable)['date'] === '2026-12-11');
    Notification::assertNotSentTo($psycho, CalendarEventRescheduledNotification::class);
});
