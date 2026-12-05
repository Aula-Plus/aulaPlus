<?php

use App\Enums\AssessmentType;
use App\Enums\ClassSessionStatus;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\School;
use App\Models\SchoolGrade;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

// The classes and assessments of a group and of a student, for Psicopedagogía
// and Dirección (ClickUp 1dfd3mc6fjv, delivery 2).

function groupWorkSetup(): array
{
    $school = School::factory()->create();
    $grade = SchoolGrade::query()->orderBy('position')->first();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id, 'name' => '5°A', 'school_grade_id' => $grade->id]);
    $lastYearGroup = Group::factory()->create(['school_id' => $school->id, 'name' => '4°A']);
    $otherGroup = Group::factory()->create(['school_id' => $school->id, 'name' => '5°B']);
    $math = leadGroup($group, $teacher, Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']));
    $language = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Lengua']);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $student->groups()->attach($group, ['school_year' => 2026]);
    $student->groups()->attach($lastYearGroup, ['school_year' => 2025]);

    $psychopedagogue = User::factory()->forSchool($school)->psychopedagogue()->create();
    $director = User::factory()->forSchool($school)->director()->create();

    return compact('school', 'grade', 'teacher', 'group', 'lastYearGroup', 'otherGroup', 'math', 'language', 'student', 'psychopedagogue', 'director');
}

it('lists every class of a group for Psicopedagogía and Dirección, newest first, with filters', function () {
    $s = groupWorkSetup();
    $old = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'subject_id' => $s['math']->id, 'date' => '2026-03-10']);
    $recent = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'subject_id' => $s['language']->id, 'date' => '2026-11-10', 'status' => ClassSessionStatus::Cancelled]);
    ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['otherGroup']->id]);

    foreach ([$s['psychopedagogue'], $s['director']] as $user) {
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $recent->id)
            ->assertJsonPath('data.1.id', $old->id)
            ->assertJsonPath('data.1.group.grade', $s['grade']->label)
            ->assertJsonPath('filters.subjects', [['id' => $s['language']->id, 'name' => 'Lengua'], ['id' => $s['math']->id, 'name' => 'Matemática']]);

        $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions?subject_id={$s['math']->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
        $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions?status=cancelled")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $recent->id);
    }
});

it('lists every assessment of a group, whoever created it, with the type filter', function () {
    $s = groupWorkSetup();
    $colleague = User::factory()->forSchool($s['school'])->teacher()->create();
    $written = Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'subject_id' => $s['math']->id, 'teacher_id' => $s['teacher']->id, 'type' => AssessmentType::Written, 'administered_at' => '2026-05-01']);
    $oral = Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'subject_id' => $s['language']->id, 'teacher_id' => $colleague->id, 'type' => AssessmentType::Oral, 'administered_at' => '2026-09-01']);
    Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['otherGroup']->id, 'teacher_id' => $colleague->id]);

    Sanctum::actingAs($s['psychopedagogue']);

    $this->getJson("/api/v1/groups/{$s['group']->id}/work/assessments")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $oral->id)
        ->assertJsonPath('data.1.id', $written->id);
    $this->getJson("/api/v1/groups/{$s['group']->id}/work/assessments?type=written")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $written->id);
});

it('lists the classes and assessments of every group the student has been in', function () {
    $s = groupWorkSetup();
    $thisYear = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'subject_id' => $s['math']->id, 'date' => '2026-06-01']);
    $lastYear = ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['lastYearGroup']->id, 'date' => '2025-06-01']);
    ClassSession::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['otherGroup']->id]);
    $assessment = Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['group']->id, 'teacher_id' => $s['teacher']->id]);
    Assessment::factory()->create(['school_id' => $s['school']->id, 'group_id' => $s['otherGroup']->id, 'teacher_id' => $s['teacher']->id]);

    Sanctum::actingAs($s['director']);

    $this->getJson("/api/v1/students/{$s['student']->id}/work/class-sessions")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $thisYear->id)
        ->assertJsonPath('data.1.id', $lastYear->id)
        ->assertJsonCount(2, 'filters.groups');
    $this->getJson("/api/v1/students/{$s['student']->id}/work/class-sessions?group_id={$s['lastYearGroup']->id}")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $lastYear->id);
    $this->getJson("/api/v1/students/{$s['student']->id}/work/assessments")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assessment->id);
});

it('is for Psicopedagogía and Dirección: a teacher gets 403, even in their own group', function () {
    $s = groupWorkSetup();
    Sanctum::actingAs($s['teacher']);

    $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions")->assertForbidden();
    $this->getJson("/api/v1/groups/{$s['group']->id}/work/assessments")->assertForbidden();
    $this->getJson("/api/v1/students/{$s['student']->id}/work/class-sessions")->assertForbidden();
    $this->getJson("/api/v1/students/{$s['student']->id}/work/assessments")->assertForbidden();
});

it('rejects guests', function () {
    $s = groupWorkSetup();

    $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions")->assertUnauthorized();
    $this->getJson("/api/v1/students/{$s['student']->id}/work/assessments")->assertUnauthorized();
});

it('never reaches another school\'s group or student, nor takes its ids as filters', function () {
    $s = groupWorkSetup();
    $other = groupWorkSetup();
    ClassSession::factory()->create(['school_id' => $other['school']->id, 'group_id' => $other['group']->id]);

    Sanctum::actingAs($s['psychopedagogue']);

    $this->getJson("/api/v1/groups/{$other['group']->id}/work/class-sessions")->assertNotFound();
    $this->getJson("/api/v1/groups/{$other['group']->id}/work/assessments")->assertNotFound();
    $this->getJson("/api/v1/students/{$other['student']->id}/work/class-sessions")->assertNotFound();
    $this->getJson("/api/v1/students/{$other['student']->id}/work/assessments")->assertNotFound();
    $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions?subject_id={$other['math']->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('subject_id');
});

it('validates the filters', function () {
    $s = groupWorkSetup();
    Sanctum::actingAs($s['director']);

    $this->getJson("/api/v1/groups/{$s['group']->id}/work/class-sessions?status=finished&page=0")->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'page']);
    $this->getJson("/api/v1/students/{$s['student']->id}/work/assessments?type=essay")->assertUnprocessable()
        ->assertJsonValidationErrors(['type']);
});
