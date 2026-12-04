<?php

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\CurricularFramework;
use App\Models\Group;
use App\Models\OfficialScale;
use App\Models\School;
use App\Models\SchoolScaleEquivalence;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\OfficialScaleSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * «Escala de rúbrica» in the student's Evolución and the group's «Desempeño
 * del grupo» (PA-088; ClickUp 1dfd3mc6exj): in Primaria the loaded levels make
 * the axis, with the names and order of the scale, never converted to numbers.
 */

beforeEach(function () {
    $this->seed(OfficialScaleSeeder::class);
});

function rubricScale(): OfficialScale
{
    return OfficialScale::query()->where('key', 'anep_ebi_primary')->with('levels')->firstOrFail();
}

/**
 * @return array{school: School, teacher: User, group: Group, assessment: Assessment, students: list<Student>}
 */
function rubricScenario(string $level = 'primary'): array
{
    $school = School::factory()->create();
    $school->curricularFrameworks()->attach(
        CurricularFramework::query()->where('name', 'ANEP EBI')->firstOrFail(),
        ['active' => true],
    );
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->atLevel($level)->create(['school_id' => $school->id]);
    $subject = leadGroup($group, $teacher);
    $assessment = Assessment::factory()->create([
        'group_id' => $group->id, 'teacher_id' => $teacher->id, 'subject_id' => $subject->id,
        'administered_at' => now()->startOfYear()->addMonths(3),
    ]);
    $students = [];
    foreach (range(1, 3) as $i) {
        $student = Student::factory()->create(['school_id' => $school->id]);
        $student->groups()->attach($group, ['school_year' => now()->year]);
        $students[] = $student;
    }

    return compact('school', 'teacher', 'group', 'assessment', 'students');
}

it('gives the student timeline the level results and the scale levels in order, never a number on the numeric line', function () {
    ['teacher' => $teacher, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    $levels = rubricScale()->levels;
    AssessmentResult::factory()->for($assessment)->for($students[0])
        ->create(['score' => null, 'official_scale_level_id' => $levels[1]->id, 'numeric_grade' => 9]);
    Sanctum::actingAs($teacher);

    $response = $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk();

    // The «Nota de 1 a 10» line stays without it: no invented conversion.
    expect($response->json('results'))->toBe([]);
    $response->assertJsonCount(1, 'rubric_results')
        ->assertJsonPath('rubric_results.0.assessment_id', $assessment->id)
        ->assertJsonPath('rubric_results.0.scale_id', rubricScale()->id)
        ->assertJsonPath('rubric_results.0.scale_level_id', $levels[1]->id)
        // The school does not show the number: none travels.
        ->assertJsonPath('rubric_results.0.numeric_grade', null)
        ->assertJsonCount(1, 'rubric_scales')
        ->assertJsonPath('rubric_scales.0.id', rubricScale()->id);
    expect(collect($response->json('rubric_scales.0.levels'))->pluck('name')->all())
        ->toBe($levels->pluck('name')->all())
        ->and(collect($response->json('rubric_scales.0.levels'))->pluck('position')->all())
        ->toBe($levels->pluck('position')->all());
});

it('sends the number next to the level only as data, when the school shows it', function () {
    ['school' => $school, 'teacher' => $teacher, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    $levels = rubricScale()->levels;
    $school->update(['show_primary_numeric_grade' => true]);
    SchoolScaleEquivalence::query()->create([
        'school_id' => $school->id, 'official_scale_level_id' => $levels[1]->id, 'numeric_grade' => 8,
    ]);
    AssessmentResult::factory()->for($assessment)->for($students[0])
        ->create(['score' => null, 'official_scale_level_id' => $levels[1]->id]);
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk()
        ->assertJsonPath('rubric_results.0.scale_level_id', $levels[1]->id)
        ->assertJsonPath('rubric_results.0.numeric_grade', 8)
        ->assertJsonPath('rubric_scales.0.levels.1.numeric_grade', 8)
        ->assertJsonPath('rubric_scales.0.levels.0.numeric_grade', null);
});

it('tells both charts whether the school shows the number next to the level', function () {
    ['school' => $school, 'teacher' => $teacher, 'group' => $group, 'students' => $students] = rubricScenario();
    $school->update(['show_primary_numeric_grade' => false]);
    Sanctum::actingAs($teacher);

    // Switched off (PA-094): the chart offers no «Nota de 1 a 10» (Eitán, 03/12).
    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk()
        ->assertJsonPath('numeric_grade_shown', false);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertOk()
        ->assertJsonPath('numeric_grade_shown', false);

    $school->update(['show_primary_numeric_grade' => true]);

    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk()
        ->assertJsonPath('numeric_grade_shown', true);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertOk()
        ->assertJsonPath('numeric_grade_shown', true);
});

it('offers the rubric axis to a Primaria group before any level is loaded', function () {
    ['teacher' => $teacher, 'group' => $group, 'students' => $students] = rubricScenario();
    Sanctum::actingAs($teacher);
    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk()
        ->assertJsonCount(1, 'rubric_scales')
        ->assertJsonPath('rubric_results', []);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertOk()
        ->assertJsonCount(1, 'rubric_scales');
});

it('never offers the rubric axis outside Primaria', function () {
    ['teacher' => $secondaryTeacher, 'group' => $secondary, 'assessment' => $test, 'students' => $secondaryStudents] = rubricScenario('lower_secondary');
    AssessmentResult::factory()->for($test)->for($secondaryStudents[0])->create(['score' => 7]);
    Sanctum::actingAs($secondaryTeacher);
    $this->getJson("/api/v1/students/{$secondaryStudents[0]->id}/performance-timeline")->assertOk()
        ->assertJsonPath('rubric_scales', [])
        ->assertJsonPath('rubric_results', [])
        ->assertJsonCount(1, 'results');
    $this->getJson("/api/v1/groups/{$secondary->id}/performance-timeline")->assertOk()
        ->assertJsonPath('rubric_scales', [])
        ->assertJsonPath('rubric_results', []);
});

it('gives the group one point per level reached in each assessment, with a count and no student', function () {
    ['teacher' => $teacher, 'group' => $group, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    $levels = rubricScale()->levels;
    AssessmentResult::factory()->for($assessment)->for($students[0])->create(['score' => null, 'official_scale_level_id' => $levels[0]->id]);
    AssessmentResult::factory()->for($assessment)->for($students[1])->create(['score' => null, 'official_scale_level_id' => $levels[0]->id]);
    AssessmentResult::factory()->for($assessment)->for($students[2])->create(['score' => null, 'official_scale_level_id' => $levels[2]->id]);
    Sanctum::actingAs($teacher);

    $response = $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertOk();

    expect($response->json('results'))->toBe([]);
    $points = collect($response->json('rubric_results'));
    expect($points)->toHaveCount(2)
        ->and($points->firstWhere('scale_level_id', $levels[0]->id)['students_count'])->toBe(2)
        ->and($points->firstWhere('scale_level_id', $levels[2]->id)['students_count'])->toBe(1)
        ->and(array_keys($points->first()))->toBe(['assessment_id', 'assessment_type', 'administered_at', 'scale_id', 'scale_level_id', 'students_count']);
});

it('keeps the window on the rubric line', function () {
    ['teacher' => $teacher, 'group' => $group, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    AssessmentResult::factory()->for($assessment)->for($students[0])
        ->create(['score' => null, 'official_scale_level_id' => rubricScale()->levels[0]->id]);
    Sanctum::actingAs($teacher);
    $after = $assessment->administered_at->copy()->addDay()->toDateString();

    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline?from={$after}")->assertOk()
        ->assertJsonPath('rubric_results', []);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline?from={$after}")->assertOk()
        ->assertJsonPath('rubric_results', []);
});

it('hides the level results of another subject from a teacher limited to their own', function () {
    ['school' => $school, 'group' => $group, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    AssessmentResult::factory()->for($assessment)->for($students[0])
        ->create(['score' => null, 'official_scale_level_id' => rubricScale()->levels[0]->id]);
    $otherTeacher = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($group, $otherTeacher);
    Sanctum::actingAs($otherTeacher);

    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertOk()
        ->assertJsonPath('rubric_results', []);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertOk()
        ->assertJsonPath('rubric_results', []);
});

it('keeps another school and roles without access out', function () {
    ['group' => $group, 'students' => $students] = rubricScenario();
    $outsider = User::factory()->forSchool(School::factory()->create())->psychopedagogue()->create();
    Sanctum::actingAs($outsider);
    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertNotFound();
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertNotFound();

    $stranger = User::factory()->forSchool($group->school)->teacher()->create();
    Sanctum::actingAs($stranger);
    $this->getJson("/api/v1/students/{$students[0]->id}/performance-timeline")->assertForbidden();
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline")->assertForbidden();

    $teacher = $group->teachers()->first();
    Sanctum::actingAs($teacher);
    $this->getJson("/api/v1/groups/{$group->id}/performance-timeline?from=2026-05-01&to=2026-04-01")->assertUnprocessable();
});

it('counts the level results per subject so «Desempeño por materia» never says 0 over loaded levels', function () {
    ['teacher' => $teacher, 'assessment' => $assessment, 'students' => $students] = rubricScenario();
    AssessmentResult::factory()->for($assessment)->for($students[0])
        ->create(['score' => null, 'official_scale_level_id' => rubricScale()->levels[0]->id]);
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/students/{$students[0]->id}/tracking")->assertOk()
        ->assertJsonPath('data.by_subject.0.assessment_count', 0)
        ->assertJsonPath('data.by_subject.0.scale_level_count', 1);
});

it('does not carry last year\'s Primaria levels into a student promoted to 7.°', function () {
    ['school' => $school, 'group' => $primary, 'assessment' => $oldTest, 'students' => $students] = rubricScenario();
    $student = $students[0];
    $lastYear = now()->year - 1;
    $primary->update(['school_year' => $lastYear]);
    $oldTest->update(['administered_at' => now()->subYear()->startOfYear()->addMonths(3)]);
    $student->groups()->updateExistingPivot($primary->id, ['school_year' => $lastYear]);
    AssessmentResult::factory()->for($oldTest)->for($student)
        ->create(['score' => null, 'official_scale_level_id' => rubricScale()->levels[0]->id]);

    $secondary = Group::factory()->atLevel('lower_secondary')->create(['school_id' => $school->id]);
    $secondaryTeacher = User::factory()->forSchool($school)->teacher()->create();
    $subject = leadGroup($secondary, $secondaryTeacher);
    $student->groups()->attach($secondary, ['school_year' => now()->year]);
    $test = Assessment::factory()->create([
        'group_id' => $secondary->id, 'teacher_id' => $secondaryTeacher->id, 'subject_id' => $subject->id,
        'administered_at' => now()->startOfYear()->addMonths(3),
    ]);
    AssessmentResult::factory()->for($test)->for($student)->create(['score' => 8]);

    Sanctum::actingAs(User::factory()->forSchool($school)->psychopedagogue()->create());
    $from = now()->startOfYear()->toDateString();
    $to = now()->endOfYear()->toDateString();

    // This year's chart opens on «Nota de 1 a 10»: no rubric axis is offered.
    $this->getJson("/api/v1/students/{$student->id}/performance-timeline?from={$from}&to={$to}")->assertOk()
        ->assertJsonPath('rubric_scales', [])
        ->assertJsonPath('rubric_results', [])
        ->assertJsonCount(1, 'results');

    // Last year's window still reads its levels on the rubric axis.
    $this->getJson("/api/v1/students/{$student->id}/performance-timeline?from={$lastYear}-01-01&to={$lastYear}-12-31")->assertOk()
        ->assertJsonCount(1, 'rubric_scales')
        ->assertJsonCount(1, 'rubric_results');

    // «Desempeño por materia» stays (decision 2A): no current-year level, and
    // no empty row for the old Primaria subject.
    $bySubject = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk()->json('data.by_subject');
    expect($bySubject)->toHaveCount(1)
        ->and($bySubject[0]['subject_id'])->toBe($subject->id)
        ->and($bySubject[0]['assessment_count'])->toBe(1)
        ->and($bySubject[0]['scale_level_count'])->toBe(0);
});
