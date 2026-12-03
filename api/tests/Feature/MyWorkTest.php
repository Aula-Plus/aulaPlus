<?php

use App\Enums\AssessmentType;
use App\Enums\ClassSessionStatus;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\School;
use App\Models\SchoolGrade;
use App\Models\Subject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

// «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv, delivery 1).

function myWorkSetup(): array
{
    $school = School::factory()->create();
    [$first, $second] = SchoolGrade::query()->orderBy('position')->take(2)->get()->all();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $groupA = Group::factory()->create(['school_id' => $school->id, 'name' => '5°A', 'school_grade_id' => $first->id]);
    $groupB = Group::factory()->create(['school_id' => $school->id, 'name' => '6°B', 'school_grade_id' => $second->id]);
    $math = leadGroup($groupA, $teacher, Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']));
    $language = leadGroup($groupB, $teacher, Subject::factory()->create(['school_id' => $school->id, 'name' => 'Lengua']));

    return compact('school', 'teacher', 'groupA', 'groupB', 'math', 'language', 'first', 'second');
}

it('lists every class of the group-subjects the teacher leads, newest first, with filters', function () {
    $s = myWorkSetup();
    $old = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupA']->id, 'subject_id' => $s['math']->id, 'date' => '2026-03-10']);
    $recent = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupB']->id, 'subject_id' => $s['language']->id, 'date' => '2026-11-10', 'status' => ClassSessionStatus::Cancelled]);
    // A colleague's subject in the same group is not the teacher's class.
    $otherSubject = Subject::factory()->create(['school_id' => $s['school']->id]);
    ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupA']->id, 'subject_id' => $otherSubject->id]);
    // A group the teacher doesn't lead.
    ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => Group::factory()->create(['school_id' => $s['school']->id])->id]);

    Sanctum::actingAs($s['teacher']);

    $this->getJson('/api/v1/my-class-sessions')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $recent->id)
        ->assertJsonPath('data.0.group.grade', $s['second']->label)
        ->assertJsonPath('data.1.id', $old->id)
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('filters.groups', [['id' => $s['groupA']->id, 'name' => '5°A'], ['id' => $s['groupB']->id, 'name' => '6°B']])
        ->assertJsonPath('filters.subjects', [['id' => $s['language']->id, 'name' => 'Lengua'], ['id' => $s['math']->id, 'name' => 'Matemática']])
        ->assertJsonCount(2, 'filters.grades');

    $this->getJson('/api/v1/my-class-sessions?group_id='.$s['groupA']->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
    $this->getJson('/api/v1/my-class-sessions?school_grade_id='.$s['second']->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $recent->id);
    $this->getJson('/api/v1/my-class-sessions?subject_id='.$s['math']->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
    $this->getJson('/api/v1/my-class-sessions?status=cancelled')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $recent->id);
});

it('lists the assessments the teacher created, with filters by group, generación, subject and type', function () {
    $s = myWorkSetup();
    $written = Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupA']->id, 'subject_id' => $s['math']->id, 'teacher_id' => $s['teacher']->id, 'type' => AssessmentType::Written, 'administered_at' => '2026-05-01']);
    $oral = Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupB']->id, 'subject_id' => $s['language']->id, 'teacher_id' => $s['teacher']->id, 'type' => AssessmentType::Oral, 'administered_at' => '2026-09-01']);
    // A colleague's assessment of the same group.
    Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['groupA']->id, 'teacher_id' => User::factory()->forSchool($s['school'])->teacher()->create()->id]);

    Sanctum::actingAs($s['teacher']);

    $this->getJson('/api/v1/my-assessments')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $oral->id)
        ->assertJsonPath('data.0.type', 'oral')
        ->assertJsonPath('data.1.id', $written->id);

    $this->getJson('/api/v1/my-assessments?type=written')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $written->id);
    $this->getJson('/api/v1/my-assessments?school_grade_id='.$s['second']->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $oral->id);
    $this->getJson('/api/v1/my-assessments?group_id='.$s['groupA']->id.'&subject_id='.$s['math']->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $written->id);
});

it('paginates the accumulated list', function () {
    $s = myWorkSetup();
    ClassSession::factory()->count(30)->create(['school_id' => $s['school']->id, 'group_id' => $s['groupA']->id, 'subject_id' => $s['math']->id]);

    Sanctum::actingAs($s['teacher']);

    $this->getJson('/api/v1/my-class-sessions')->assertOk()
        ->assertJsonCount(25, 'data')->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.total', 30);
    $this->getJson('/api/v1/my-class-sessions?page=2')->assertOk()->assertJsonCount(5, 'data');
});

it('is a teacher list: Psicopedagogía and Dirección get 403, guests 401', function () {
    $s = myWorkSetup();

    foreach ([User::factory()->forSchool($s['school'])->psychopedagogue()->create(), User::factory()->forSchool($s['school'])->director()->create()] as $user) {
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/my-class-sessions')->assertForbidden();
        $this->getJson('/api/v1/my-assessments')->assertForbidden();
    }
});

it('rejects guests', function () {
    $this->getJson('/api/v1/my-class-sessions')->assertUnauthorized();
    $this->getJson('/api/v1/my-assessments')->assertUnauthorized();
});

it('never shows another school\'s classes or assessments, and rejects its ids as filters', function () {
    $s = myWorkSetup();
    $other = myWorkSetup();
    ClassSession::factory()->create(['school_id' => $other['school']->id, 'group_id' => $other['groupA']->id, 'subject_id' => $other['math']->id]);
    Assessment::factory()->create(['school_id' => $other['school']->id, 'group_id' => $other['groupA']->id, 'teacher_id' => $other['teacher']->id]);

    Sanctum::actingAs($s['teacher']);

    $this->getJson('/api/v1/my-class-sessions')->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'filters.groups');
    $this->getJson('/api/v1/my-assessments')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/my-class-sessions?group_id='.$other['groupA']->id)->assertUnprocessable()->assertJsonValidationErrors('group_id');
    $this->getJson('/api/v1/my-assessments?subject_id='.$other['math']->id)->assertUnprocessable()->assertJsonValidationErrors('subject_id');
});

it('validates the filters', function () {
    $s = myWorkSetup();
    Sanctum::actingAs($s['teacher']);

    $this->getJson('/api/v1/my-class-sessions?status=finished&group_id=abc&page=0')->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'group_id', 'page']);
    $this->getJson('/api/v1/my-assessments?type=essay&school_grade_id=999999')->assertUnprocessable()
        ->assertJsonValidationErrors(['type', 'school_grade_id']);
});
