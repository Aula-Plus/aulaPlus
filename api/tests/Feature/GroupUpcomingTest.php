<?php

use App\Enums\ClassSessionStatus;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * «Próximas clases y evaluaciones» of a group (PA-124, ClickUp 1dfd3mc56kp
 * entrega 2): the next two weeks, each with whether the caller follows it.
 * Only what the caller can already see; another school's group is a 404.
 */

/**
 * @return array{school: School, teacher: User, group: Group, subject: Subject, class: ClassSession, assessment: Assessment}
 */
function upcomingScenario(): array
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id, 'name' => '5°A']);
    $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    leadGroup($group, $teacher, $subject);
    $class = ClassSession::factory()->create([
        'group_id' => $group->id, 'subject_id' => $subject->id, 'date' => '2026-12-15', 'start_time' => '10:15',
        'title' => 'Fracciones equivalentes',
    ]);
    $assessment = Assessment::factory()->create([
        'school_id' => $school->id, 'group_id' => $group->id, 'subject_id' => $subject->id,
        'teacher_id' => $teacher->id, 'administered_at' => '2026-12-18',
    ]);

    return compact('school', 'teacher', 'group', 'subject', 'class', 'assessment');
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
});

it('lists the next two weeks of classes and assessments for the school-wide roles, with «Seguir»', function (string $role) {
    ['school' => $school, 'group' => $group, 'subject' => $subject, 'class' => $class, 'assessment' => $assessment] = upcomingScenario();
    // Out of the window, cancelled, or of another group: not listed.
    ClassSession::factory()->create(['group_id' => $group->id, 'subject_id' => $subject->id, 'date' => '2026-12-09']);
    ClassSession::factory()->create(['group_id' => $group->id, 'subject_id' => $subject->id, 'date' => '2026-12-25']);
    ClassSession::factory()->create(['group_id' => $group->id, 'subject_id' => $subject->id, 'date' => '2026-12-16', 'status' => ClassSessionStatus::Cancelled]);
    ClassSession::factory()->create(['group_id' => Group::factory()->create(['school_id' => $school->id])->id, 'date' => '2026-12-16']);
    Assessment::factory()->create(['school_id' => $school->id, 'group_id' => $group->id, 'administered_at' => '2026-12-01']);
    $user = User::factory()->forSchool($school)->{$role}()->create();
    Sanctum::actingAs($user);

    $this->putJson("/api/v1/class-sessions/{$class->id}/follow")->assertOk();

    $data = $this->getJson("/api/v1/groups/{$group->id}/upcoming")->assertOk()->json('data');

    expect($data['from'])->toBe('2026-12-10')
        ->and($data['until'])->toBe('2026-12-24')
        ->and($data['classes'])->toHaveCount(1)
        ->and($data['classes'][0])->toMatchArray([
            'id' => $class->id, 'title' => 'Fracciones equivalentes', 'date' => '2026-12-15', 'time' => '10:15', 'followed' => true,
        ])
        ->and($data['assessments'])->toHaveCount(1)
        ->and($data['assessments'][0])->toMatchArray(['id' => $assessment->id, 'date' => '2026-12-18', 'followed' => false]);
})->with(['psychopedagogue', 'director']);

it('gives a teacher of the group only the classes of the subjects they teach', function () {
    ['school' => $school, 'group' => $group, 'class' => $class] = upcomingScenario();
    $other = User::factory()->forSchool($school)->teacher()->create();
    $otherSubject = leadGroup($group, $other);
    $own = ClassSession::factory()->create(['group_id' => $group->id, 'subject_id' => $otherSubject->id, 'date' => '2026-12-11']);
    Sanctum::actingAs($other);

    $data = $this->getJson("/api/v1/groups/{$group->id}/upcoming")->assertOk()->json('data');

    expect(collect($data['classes'])->pluck('id')->all())->toBe([$own->id])
        ->not->toContain($class->id)
        // The group's «Evaluaciones» list rule: a teacher of the group sees them.
        ->and($data['assessments'])->toHaveCount(1);
});

it('refuses a teacher who does not teach the group', function () {
    ['school' => $school, 'group' => $group] = upcomingScenario();
    Sanctum::actingAs(User::factory()->forSchool($school)->teacher()->create());

    $this->getJson("/api/v1/groups/{$group->id}/upcoming")->assertForbidden();
});

it('never reaches a group of another school', function () {
    ['group' => $group] = upcomingScenario();
    Sanctum::actingAs(User::factory()->forSchool(School::factory()->create())->director()->create());

    $this->getJson("/api/v1/groups/{$group->id}/upcoming")->assertNotFound();
});

it('requires authentication', function () {
    ['group' => $group] = upcomingScenario();

    $this->getJson("/api/v1/groups/{$group->id}/upcoming")->assertUnauthorized();
});
