<?php

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Crossing;
use App\Models\Group;
use App\Models\Indicator;
use App\Models\School;
use App\Models\SchoolGrade;
use App\Models\ScreeningTestApplication;
use App\Models\ScreeningTestResult;
use App\Models\ScreeningTestType;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy;
use Database\Seeders\OfficialScaleSeeder;
use Laravel\Sanctum\Sanctum;

/**
 * Screen 30 «Indicadores y cruces», second delivery (ClickUp 1dfd3mc4bgp):
 * the indicator in the student file and the group profile, the crossing
 * reading and badge for Psicopedagogía and Dirección only, and the grade rule
 * of a subject axis of the chart.
 */
function viewsScenario(): array
{
    test()->seed(OfficialScaleSeeder::class);
    $school = School::factory()->create();
    Tenancy::useSchool($school->id);
    $year = now()->year;
    $grade = SchoolGrade::query()->where('key', 'primary_5')->value('id');
    $a = Group::factory()->create(['school_id' => $school->id, 'name' => '5.°A', 'school_grade_id' => $grade, 'school_year' => $year]);
    $b = Group::factory()->create(['school_id' => $school->id, 'name' => '5.°B', 'school_grade_id' => $grade, 'school_year' => $year]);
    $studentsA = Student::factory()->count(4)->create(['school_id' => $school->id]);
    $studentsB = Student::factory()->count(2)->create(['school_id' => $school->id]);
    $a->students()->attach($studentsA->pluck('id'), ['school_year' => $year]);
    $b->students()->attach($studentsB->pluck('id'), ['school_year' => $year]);

    $reading = ScreeningTestType::factory()->create(['school_id' => $school->id, 'name' => 'Comprensión lectora', 'frequency' => 'yearly', 'taken_every_year' => true]);
    $applications = [];
    foreach ([[$a, $studentsA[0], 20], [$a, $studentsA[1], 30], [$a, $studentsA[2], 35], [$a, $studentsA[3], 80], [$b, $studentsB[0], 25], [$b, $studentsB[1], 90]] as [$group, $student, $score]) {
        $applications[$group->id] ??= ScreeningTestApplication::factory()->create([
            'school_id' => $school->id, 'screening_test_type_id' => $reading->id, 'group_id' => $group->id, 'application_date' => now()->startOfYear()->addMonths(3)->toDateString(),
        ]);
        ScreeningTestResult::factory()->create(['school_id' => $school->id, 'screening_test_application_id' => $applications[$group->id]->id, 'student_id' => $student->id, 'score' => $score]);
    }

    $everywhere = ['profile_band', 'profile_bar', 'profile_bell', 'profile_timeline', 'group_band_bars', 'group_points', 'cross_chart'];
    $staffOnly = Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Lectura', 'inputs' => [['type' => 'screening', 'id' => $reading->id]], 'display_places' => $everywhere,
    ]);
    $open = Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Abierta a docentes', 'inputs' => [['type' => 'screening', 'id' => $reading->id]],
        'display_places' => ['profile_band', 'group_band_bars'], 'teacher_visible' => true,
    ]);
    $chartOnly = Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Solo gráfico', 'inputs' => [['type' => 'screening', 'id' => $reading->id]], 'display_places' => ['cross_chart'],
    ]);
    $crossing = Crossing::factory()->create([
        'school_id' => $school->id, 'name' => 'Lectura baja', 'reading' => 'El equipo mira la lectura de cerca.',
        'conditions' => [['source' => ['type' => 'indicator', 'id' => $staffOnly->id], 'operator' => 'band', 'value' => 'Bajo']],
    ]);

    $psycho = User::factory()->forSchool($school)->psychopedagogue()->create();
    $director = User::factory()->forSchool($school)->director()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $teacherB = User::factory()->forSchool($school)->teacher()->create();
    leadGroup($a, $teacher);
    leadGroup($b, $teacherB);

    return compact('school', 'year', 'grade', 'a', 'b', 'studentsA', 'studentsB', 'reading', 'staffOnly', 'open', 'chartOnly', 'crossing', 'psycho', 'director', 'teacher', 'teacherB');
}

it('shows Psicopedagogía every profile indicator with what each display needs, and the reading with its rule', function () {
    ['psycho' => $psycho, 'studentsA' => $studentsA, 'staffOnly' => $staffOnly, 'crossing' => $crossing, 'year' => $year] = viewsScenario();
    Sanctum::actingAs($psycho);

    $response = $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()
        // Ordered by name; «Solo gráfico» has no place in the file.
        ->assertJsonCount(2, 'data.indicators')
        ->assertJsonPath('data.indicators.0.name', 'Abierta a docentes')
        ->assertJsonPath('data.indicators.0.display_places', ['profile_band'])
        ->assertJsonPath('data.indicators.0.group_range', null)
        ->assertJsonPath('data.indicators.1.id', $staffOnly->id)
        ->assertJsonPath('data.indicators.1.display_places', ['profile_band', 'profile_bar', 'profile_bell', 'profile_timeline'])
        ->assertJsonPath('data.indicators.1.value', 20)
        ->assertJsonPath('data.indicators.1.band.name', 'Bajo')
        ->assertJsonPath('data.indicators.1.band.meaning', 'Seguimiento cercano.')
        ->assertJsonPath('data.indicators.1.scale', ['min' => 0, 'max' => 100])
        ->assertJsonPath('data.indicators.1.group_range', ['min' => 20, 'max' => 80, 'size' => 4, 'group_name' => '5.°A'])
        ->assertJsonPath('data.indicators.1.bell.population.kind', 'grade_year')
        ->assertJsonPath('data.indicators.1.bell.population.size', 6)
        ->assertJsonPath('data.indicators.1.timeline', [['year' => $year, 'value' => 20, 'band' => 'Bajo', 'band_color' => 'red']])
        ->assertJsonCount(1, 'data.crossings')
        ->assertJsonPath('data.crossings.0.id', $crossing->id)
        ->assertJsonPath('data.crossings.0.reading', 'El equipo mira la lectura de cerca.')
        ->assertJsonPath('data.crossings.0.conditions.0.source.name', 'Lectura')
        ->assertJsonPath('data.crossings.0.conditions.0.operator', 'band')
        ->assertJsonPath('data.crossings.0.conditions.0.value', 'Bajo');

    // The file names nobody else.
    expect($response->getContent())->not->toContain($studentsA[1]->full_name);

    // A student no crossing reaches has no reading.
    $this->getJson("/api/v1/students/{$studentsA[3]->id}/indicators")->assertOk()
        ->assertJsonPath('data.indicators.1.band.name', 'Esperado')
        ->assertJsonCount(0, 'data.crossings');
});

it('gives a teacher only the indicators with «+ Docentes», never a crossing', function () {
    ['teacher' => $teacher, 'studentsA' => $studentsA, 'a' => $a, 'open' => $open, 'reading' => $reading] = viewsScenario();
    Sanctum::actingAs($teacher);

    // The screening has «lo ven los docentes» off: «+ Docentes» doesn't open
    // it (Eitán, 05/12, 1A), so the teacher gets no score of it anywhere.
    $closed = $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()
        ->assertJsonCount(0, 'data.indicators');
    expect($closed->getContent())->not->toContain('"value"');
    $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertOk()->assertJsonCount(0, 'data.indicators');

    $reading->update(['teacher_visible' => true]);

    $student = $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()
        ->assertJsonCount(1, 'data.indicators')
        ->assertJsonPath('data.indicators.0.id', $open->id)
        ->assertJsonPath('data.crossings', null);
    expect($student->getContent())->not->toContain('Lectura baja')
        ->not->toContain('El equipo mira la lectura de cerca.');

    $group = $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertOk()
        ->assertJsonCount(1, 'data.indicators')
        ->assertJsonPath('data.indicators.0.id', $open->id)
        ->assertJsonPath('data.crossings', null);
    expect($group->getContent())->not->toContain('Lectura baja');

    // Not even the badge's list.
    $this->getJson('/api/v1/crossings/matches')->assertForbidden();
});

it('shows the group bars per band and points with who each one is, and only a count of crossings', function () {
    ['director' => $director, 'a' => $a, 'studentsA' => $studentsA, 'staffOnly' => $staffOnly, 'crossing' => $crossing] = viewsScenario();
    Sanctum::actingAs($director);

    $response = $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertOk()
        ->assertJsonCount(2, 'data.indicators')
        ->assertJsonPath('data.indicators.0.points', null)
        ->assertJsonPath('data.indicators.1.id', $staffOnly->id)
        ->assertJsonPath('data.indicators.1.display_places', ['group_band_bars', 'group_points'])
        ->assertJsonPath('data.indicators.1.group_size', 4)
        ->assertJsonPath('data.indicators.1.students_with_data', 4)
        ->assertJsonPath('data.indicators.1.bands.0.count', 3)
        ->assertJsonPath('data.indicators.1.bands.1.count', 0)
        ->assertJsonPath('data.indicators.1.bands.2.count', 1)
        ->assertJsonPath('data.crossings', ['students_count' => 3, 'readings' => [['id' => $crossing->id, 'name' => 'Lectura baja', 'count' => 3]]]);

    // Sorted by value, each with who it is, for hover and tap (Eitán, 04/12).
    expect($response->json('data.indicators.1.points'))->toBe([
        ['value' => 20, 'student_id' => $studentsA[0]->id, 'name' => $studentsA[0]->full_name],
        ['value' => 30, 'student_id' => $studentsA[1]->id, 'name' => $studentsA[1]->full_name],
        ['value' => 35, 'student_id' => $studentsA[2]->id, 'name' => $studentsA[2]->full_name],
        ['value' => 80, 'student_id' => $studentsA[3]->id, 'name' => $studentsA[3]->full_name],
    ]);
});

it('keeps from a teacher an indicator over grades of a subject they do not teach while the school hides them', function () {
    ['teacher' => $teacher, 'studentsA' => $studentsA, 'a' => $a, 'school' => $school] = viewsScenario();
    $other = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    $own = $a->teachers()->whereKey($teacher->id)->value('group_teacher.subject_id');
    $foreign = Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Matemática del año', 'inputs' => [['type' => 'subject', 'id' => $other->id]],
        'display_places' => ['profile_band', 'group_band_bars'], 'teacher_visible' => true,
    ]);
    $mine = Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Mi materia', 'inputs' => [['type' => 'subject', 'id' => $own]],
        'display_places' => ['profile_band'], 'teacher_visible' => true,
    ]);
    // Built from the closed one: closed as well.
    Indicator::factory()->create([
        'school_id' => $school->id, 'name' => 'Sobre Matemática', 'inputs' => [['type' => 'indicator', 'id' => $foreign->id]],
        'display_places' => ['profile_band'], 'teacher_visible' => true,
    ]);
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()
        ->assertJsonCount(1, 'data.indicators')
        ->assertJsonPath('data.indicators.0.id', $mine->id);
    $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertOk()->assertJsonCount(0, 'data.indicators');

    // Direction opens every subject live: the teacher sees all three.
    $school->update(['grades_visibility' => 'all_live']);
    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()->assertJsonCount(3, 'data.indicators');

    // Closed again: they stop showing.
    $school->update(['grades_visibility' => 'all_periodic']);
    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()->assertJsonCount(1, 'data.indicators');
});

it('tells whoever builds an indicator which datum is closed to teachers', function () {
    ['psycho' => $psycho, 'reading' => $reading] = viewsScenario();
    Sanctum::actingAs($psycho);

    $sources = collect($this->getJson('/api/v1/indicator-data')->assertOk()->json('data.sources'));
    $screening = $sources->firstWhere(fn (array $source) => $source['type'] === 'screening' && $source['id'] === $reading->id);
    expect($screening['closed_for_teachers'])->toBe([
        ['type' => 'screening', 'id' => $reading->id, 'name' => 'Comprensión lectora', 'reason' => 'screening_hidden'],
    ]);
    $indicator = $sources->firstWhere('name', 'Lectura');
    expect($indicator['closed_for_teachers'][0]['reason'])->toBe('screening_hidden');

    $reading->update(['teacher_visible' => true]);
    $sources = collect($this->getJson('/api/v1/indicator-data')->assertOk()->json('data.sources'));
    expect($sources->firstWhere('name', 'Comprensión lectora')['closed_for_teachers'])->toBe([]);
});

it('lists who reaches a crossing for the badge, only for Psicopedagogía and Dirección', function () {
    ['psycho' => $psycho, 'director' => $director, 'studentsA' => $studentsA, 'studentsB' => $studentsB] = viewsScenario();

    foreach ([$psycho, $director] as $user) {
        Sanctum::actingAs($user);
        $ids = collect($this->getJson('/api/v1/crossings/matches')->assertOk()->json('data'))->pluck('count', 'student_id');
        expect($ids->keys()->sort()->values()->all())->toBe(collect([$studentsA[0]->id, $studentsA[1]->id, $studentsA[2]->id, $studentsB[0]->id])->sort()->values()->all())
            ->and($ids->unique()->values()->all())->toBe([1]);
    }
});

it('draws the line over time with each year read with its own data', function () {
    ['psycho' => $psycho, 'school' => $school, 'grade' => $grade, 'reading' => $reading, 'studentsA' => $studentsA, 'year' => $year] = viewsScenario();
    $last = Group::factory()->create(['school_id' => $school->id, 'name' => '4.°A', 'school_grade_id' => $grade, 'school_year' => $year - 1]);
    $last->students()->attach([$studentsA[0]->id, $studentsA[1]->id], ['school_year' => $year - 1]);
    $old = ScreeningTestApplication::factory()->create([
        'school_id' => $school->id, 'screening_test_type_id' => $reading->id, 'group_id' => $last->id, 'application_date' => ($year - 1).'-05-10',
    ]);
    ScreeningTestResult::factory()->create(['school_id' => $school->id, 'screening_test_application_id' => $old->id, 'student_id' => $studentsA[0]->id, 'score' => 50]);
    Sanctum::actingAs($psycho);

    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertOk()
        ->assertJsonPath('data.indicators.1.timeline', [
            ['year' => $year - 1, 'value' => 50, 'band' => 'Medio', 'band_color' => 'yellow'],
            ['year' => $year, 'value' => 20, 'band' => 'Bajo', 'band_color' => 'red'],
        ]);

    // Last year's group shows how it ended, with last year's take.
    $this->getJson("/api/v1/groups/{$last->id}/indicators")->assertOk()
        ->assertJsonPath('data.school_year', $year - 1)
        ->assertJsonPath('data.indicators.1.points.0.value', 50)
        ->assertJsonPath('data.indicators.1.students_with_data', 1);
});

it('closes another teacher\'s student and group, and another school\'s', function () {
    ['teacherB' => $teacherB, 'studentsA' => $studentsA, 'a' => $a] = viewsScenario();
    Sanctum::actingAs($teacherB);
    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertForbidden();
    $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertForbidden();

    $other = School::factory()->create();
    $otherPsycho = User::factory()->forSchool($other)->psychopedagogue()->create();
    Tenancy::forget();
    Sanctum::actingAs($otherPsycho);
    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertNotFound();
    $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertNotFound();
    $this->getJson('/api/v1/crossings/matches')->assertOk()->assertJsonCount(0, 'data');
});

it('requires authentication for the indicator views', function () {
    ['studentsA' => $studentsA, 'a' => $a] = viewsScenario();
    Tenancy::forget();

    $this->getJson("/api/v1/students/{$studentsA[0]->id}/indicators")->assertUnauthorized();
    $this->getJson("/api/v1/groups/{$a->id}/indicators")->assertUnauthorized();
    $this->getJson('/api/v1/crossings/matches')->assertUnauthorized();
});

it('lets a subject axis of the chart choose its grade rule, and validates it', function () {
    ['psycho' => $psycho, 'school' => $school, 'a' => $a, 'studentsA' => $studentsA, 'staffOnly' => $staffOnly, 'teacher' => $teacher] = viewsScenario();
    $math = Subject::factory()->create(['school_id' => $school->id, 'name' => 'Matemática']);
    foreach ([[20, 'written', 4], [10, 'oral', 10]] as [$daysAgo, $type, $score]) {
        $test = Assessment::factory()->for($a)->create([
            'school_id' => $school->id, 'subject_id' => $math->id, 'type' => $type, 'administered_at' => now()->subDays($daysAgo)->toDateString(),
        ]);
        AssessmentResult::factory()->for($test)->for($studentsA[0])->create(['school_id' => $school->id, 'score' => $score, 'official_scale_level_id' => null]);
    }
    Sanctum::actingAs($psycho);
    $base = "/api/v1/indicator-chart?x_type=indicator&x_id={$staffOnly->id}&y_type=subject&y_id={$math->id}";

    // Every grade by default: (4 + 10) / 2.
    $this->getJson($base)->assertOk()
        ->assertJsonPath('data.y.grades', ['rule' => 'all', 'category' => null])
        ->assertJsonPath('data.points.0.y', 7);
    $this->getJson("{$base}&y_grades[rule]=category_average&y_grades[category]=written")->assertOk()
        ->assertJsonPath('data.y.grades', ['rule' => 'category_average', 'category' => 'written'])
        ->assertJsonPath('data.points.0.y', 4);
    $this->getJson("{$base}&y_grades[rule]=latest")->assertOk()
        ->assertJsonPath('data.points.0.y', 10);
    // Not a subject: no rule.
    $this->getJson($base)->assertJsonPath('data.x.grades', null);

    // Only a subject takes a rule, a category rule needs its category, and the rule must exist.
    $this->getJson("{$base}&x_grades[rule]=latest")->assertUnprocessable()->assertJsonValidationErrors('x_grades');
    $this->getJson("{$base}&y_grades[rule]=category_average")->assertUnprocessable()->assertJsonValidationErrors('y_grades.category');
    $this->getJson("{$base}&y_grades[rule]=latest&y_grades[category]=oral")->assertUnprocessable()->assertJsonValidationErrors('y_grades.category');
    $this->getJson("{$base}&y_grades[rule]=median")->assertUnprocessable()->assertJsonValidationErrors('y_grades.rule');

    Sanctum::actingAs($teacher);
    $this->getJson("{$base}&y_grades[rule]=latest")->assertForbidden();
});
