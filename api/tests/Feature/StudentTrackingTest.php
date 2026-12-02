<?php

use App\Models\Accommodation;
use App\Models\Alert;
use App\Models\Barrier;
use App\Models\Comment;
use App\Models\Group;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

it('returns aggregated tracking data for a student to a psychopedagogue, including clinical detail', function () {
    $school = School::factory()->create();
    $psychopedagogue = User::factory()->forSchool($school)->psychopedagogue()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    Accommodation::factory()->create(['student_id' => $student->id, 'active' => true]);
    Barrier::factory()->create(['student_id' => $student->id, 'active' => true]);
    Alert::factory()->create(['student_id' => $student->id, 'resolved' => false]);
    Comment::factory()->forSubject($student)->create(['content' => 'Nota de seguimiento']);
    Sanctum::actingAs($psychopedagogue);

    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();

    $response->assertJsonPath('data.accommodations_count', 1)
        ->assertJsonPath('data.barriers_count', 1)
        ->assertJsonPath('data.open_alerts_count', 1)
        ->assertJsonCount(1, 'data.accommodations')
        ->assertJsonCount(1, 'data.barriers')
        ->assertJsonCount(1, 'data.alerts')
        ->assertJsonCount(1, 'data.recent_comments');
});

// docs/prompts/04-seguimiento-institucional.md §7: no endpoint in this
// session may expose clinical data to a role that shouldn't see it per the
// Sesión 2 policy.
it('gives a teacher only counts, never clinical detail, on the same student tracking view', function () {
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    leadGroup($group, $teacher);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $student->groups()->attach($group, ['school_year' => now()->year]);
    Accommodation::factory()->create(['student_id' => $student->id, 'active' => true]);
    Barrier::factory()->create(['student_id' => $student->id, 'active' => true]);
    Alert::factory()->create(['student_id' => $student->id, 'resolved' => false]);
    Sanctum::actingAs($teacher);

    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();

    $response->assertJsonPath('data.accommodations_count', 1)
        ->assertJsonPath('data.barriers_count', 1)
        ->assertJsonPath('data.open_alerts_count', 1)
        ->assertJsonMissingPath('data.accommodations')
        ->assertJsonMissingPath('data.barriers')
        ->assertJsonMissingPath('data.alerts');
});

// Regression: the rest of the suite runs on the `array` cache store, which
// never serializes, so it masked a production 500. The `database` store (like
// file/redis) unserializes with Laravel's secure `serializable_classes => false`
// default; caching hydrated Eloquent models there brought them back as
// __PHP_Incomplete_Class, and StudentTrackingResource then called
// isVisibleTo() on a string. The endpoint must survive a serializing store on
// the *cache-hit* path.
it('serves student tracking through a serializing cache store on a cache hit', function () {
    config(['cache.default' => 'database']);
    Cache::purge('database');

    $school = School::factory()->create();
    $psychopedagogue = User::factory()->forSchool($school)->psychopedagogue()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    Accommodation::factory()->create(['student_id' => $student->id, 'active' => true]);
    Barrier::factory()->create(['student_id' => $student->id, 'active' => true]);
    Alert::factory()->create(['student_id' => $student->id, 'resolved' => false]);
    Comment::factory()->forSubject($student)->create(['content' => 'Nota de seguimiento']);
    Sanctum::actingAs($psychopedagogue);

    // First request populates the cache from live models; the second reads the
    // aggregation back through unserialize() — the path that used to 500.
    $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();
    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();

    $response->assertJsonPath('data.accommodations_count', 1)
        ->assertJsonPath('data.barriers_count', 1)
        ->assertJsonPath('data.open_alerts_count', 1)
        ->assertJsonCount(1, 'data.accommodations')
        ->assertJsonCount(1, 'data.barriers')
        ->assertJsonCount(1, 'data.alerts')
        ->assertJsonCount(1, 'data.recent_comments')
        ->assertJsonPath('data.recent_comments.0.content', 'Nota de seguimiento');
});

// The tracking page renders a "Clases" row from student.groups, so the
// endpoint must return the student *with* its groups relation loaded —
// otherwise StudentResource omits `groups` (whenLoaded) and the SPA crashes
// on student.groups.map(undefined).
it('includes the student groups in the tracking payload', function () {
    $school = School::factory()->create();
    $director = User::factory()->forSchool($school)->director()->create();
    $group = Group::factory()->create(['school_id' => $school->id, 'name' => '3ro A']);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $student->groups()->attach($group, ['school_year' => now()->year]);
    Sanctum::actingAs($director);

    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();

    $response->assertJsonPath('data.student.groups.0.name', '3ro A');
});

it('forbids a teacher with no relation to the student from viewing their tracking page', function () {
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    Sanctum::actingAs($teacher);

    $this->getJson("/api/v1/students/{$student->id}/tracking")->assertForbidden();
});

it('caches the raw student tracking aggregation for 60 seconds', function () {
    $school = School::factory()->create();
    $director = User::factory()->forSchool($school)->director()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    Sanctum::actingAs($director);

    $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();

    expect(Cache::has("student-tracking.v4.{$student->id}"))->toBeTrue();

    // A new comment created after the first request should NOT appear until
    // the 60s cache expires — proves the aggregation itself is cached.
    Comment::factory()->forSubject($student)->create(['content' => 'Comentario nuevo']);

    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();
    expect($response->json('data.recent_comments'))->toBeEmpty();
});

// The author block is only part of the student comment list (Observaciones);
// the tracking summary's recent comments keep their previous shape.
it('does not include the author in the tracking recent comments', function () {
    $school = School::factory()->create();
    $psychopedagogue = User::factory()->forSchool($school)->psychopedagogue()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    Comment::factory()->forSubject($student)->create(['author_id' => $psychopedagogue->id]);
    Sanctum::actingAs($psychopedagogue);

    $this->getJson("/api/v1/students/{$student->id}/tracking")
        ->assertOk()
        ->assertJsonCount(1, 'data.recent_comments')
        ->assertJsonMissingPath('data.recent_comments.0.author');
});

// ClickUp 1dfd3mc4bgc (Eitán, 17/11): wherever an accommodation is shown, a
// linked barrier is marked; with none linked, nothing is said.
it('marks the active barriers linked to each accommodation, for psychopedagogy and for a teacher', function () {
    $school = School::factory()->create();
    $psychopedagogue = User::factory()->forSchool($school)->psychopedagogue()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    leadGroup($group, $teacher);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $student->groups()->attach($group, ['school_year' => now()->year]);
    $linked = Accommodation::factory()->create(['student_id' => $student->id, 'active' => true, 'type' => 'Más tiempo']);
    $unlinked = Accommodation::factory()->create(['student_id' => $student->id, 'active' => true, 'type' => 'Lectura en voz alta']);
    $barrier = Barrier::factory()->create(['student_id' => $student->id, 'active' => true, 'description' => 'Lectura lenta']);
    $inactive = Barrier::factory()->create(['student_id' => $student->id, 'active' => false, 'description' => 'Barrera vieja']);
    $barrier->accommodations()->attach($linked->id, ['proposed_by_id' => $psychopedagogue->id, 'validated' => true]);
    $inactive->accommodations()->attach($linked->id, ['proposed_by_id' => $psychopedagogue->id, 'validated' => true]);

    Sanctum::actingAs($psychopedagogue);
    $full = collect($this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk()->json('data.accommodations'))
        ->keyBy('id');
    expect($full[$linked->id]['barriers'])->toBe([['id' => $barrier->id, 'label' => 'Lectura lenta']])
        ->and($full[$unlinked->id]['barriers'])->toBe([]);

    Sanctum::actingAs($teacher);
    $response = $this->getJson("/api/v1/students/{$student->id}/tracking")->assertOk();
    $chips = collect($response->json('data.support_chips.accommodations'))->keyBy('id');
    expect($chips[$linked->id]['barriers'])->toBe([['id' => $barrier->id, 'label' => 'Lectura lenta']])
        ->and($chips[$unlinked->id]['barriers'])->toBe([])
        // Nothing the teacher did not already get in the barrier list.
        ->and(collect($response->json('data.support_chips.barriers'))->pluck('id')->all())->toBe([$barrier->id]);
    $response->assertJsonMissingPath('data.accommodations');
});
