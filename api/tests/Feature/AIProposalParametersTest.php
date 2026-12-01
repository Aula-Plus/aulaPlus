<?php

use App\Actions\AI\BuildProposalContext;
use App\Enums\AIProposalStatus;
use App\Enums\AIProposalType;
use App\Models\AIProposal;
use App\Models\AnnualPlan;
use App\Models\CurricularFramework;
use App\Models\Group;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
 * What a proposal request may carry: only validated parameters are stored and
 * sent to the AI, a student must be of the request's group (and only an
 * individualised annual plan targets one), and a reference proposal must be
 * the requester's own, of the same group.
 */

beforeEach(function () {
    Queue::fake();
    $this->school = School::factory()->create();
    $this->teacher = User::factory()->forSchool($this->school)->teacher()->create();
    $this->group = Group::factory()->create(['school_id' => $this->school->id]);
    $this->subject = leadGroup($this->group, $this->teacher);
    $this->plan = AnnualPlan::factory()->create([
        'group_id' => $this->group->id,
        'teacher_id' => $this->teacher->id,
        'school_id' => $this->school->id,
        'subject_id' => $this->subject->id,
    ]);
    $this->framework = CurricularFramework::factory()->create();
    $this->group->curricularFrameworks()->attach($this->framework);

    $this->otherGroup = Group::factory()->create(['school_id' => $this->school->id]);
    $this->otherStudent = Student::factory()->create(['school_id' => $this->school->id]);
    $this->otherGroup->students()->attach($this->otherStudent->id, ['school_year' => now()->year]);

    $this->url = "/api/v1/groups/{$this->group->id}/assistant/generate";
    Sanctum::actingAs($this->teacher);
});

/** A valid request body of each type, for the group of beforeEach. */
function proposalBody(string $type, object $test, array $extra = []): array
{
    $parameters = match ($type) {
        'annual_plan' => ['curricular_framework_id' => $test->framework->id, 'subject_id' => $test->subject->id, 'year' => 2026],
        'unit' => ['annual_plan_id' => $test->plan->id, 'focus' => 'fracciones'],
        'class_session' => ['subject_id' => $test->subject->id, 'focus' => 'fracciones'],
        'assessment' => ['focus' => 'fracciones', 'assessment_type' => 'written', 'subject_id' => $test->subject->id],
    };

    return ['type' => $type, 'parameters' => [...$parameters, ...$extra]];
}

it('accepts each valid request', function (string $type) {
    $this->postJson($this->url, proposalBody($type, $this))->assertStatus(202);
})->with(['annual_plan', 'unit', 'class_session', 'assessment']);

it('rejects a student of another group', function (string $type) {
    $this->postJson($this->url, proposalBody($type, $this, ['student_id' => $this->otherStudent->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('parameters.student_id');

    $this->assertDatabaseCount('ai_proposals', 0);
    Queue::assertNothingPushed();
})->with(['annual_plan', 'unit', 'class_session', 'assessment']);

it('keeps a student of the group only for an individualised annual plan', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $this->group->students()->attach($student->id, ['school_year' => now()->year]);

    $this->postJson($this->url, proposalBody('annual_plan', $this, ['student_id' => $student->id]))->assertStatus(202);
    $this->postJson($this->url, proposalBody('class_session', $this, ['student_id' => $student->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('parameters.student_id');

    expect(AIProposal::withoutGlobalScopes()->sole()->input_parameters['student_id'])->toBe($student->id);
});

it('stores only validated parameters', function (string $type) {
    $this->postJson($this->url, proposalBody($type, $this, ['invented_key' => 'INVENTED-MARK']))->assertStatus(202);

    $stored = AIProposal::withoutGlobalScopes()->sole()->input_parameters;
    expect($stored)->not->toHaveKey('invented_key')
        ->and(json_encode($stored))->not->toContain('INVENTED-MARK');
})->with(['annual_plan', 'unit', 'class_session', 'assessment']);

it('rejects a reference proposal that is not the requester\'s own of the same group', function () {
    $colleague = User::factory()->forSchool($this->school)->teacher()->create();
    leadGroup($this->group, $colleague);
    $ofColleague = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->group->id,
        'requested_by_id' => $colleague->id,
    ]);
    $ofOtherGroup = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->otherGroup->id,
        'requested_by_id' => $this->teacher->id,
    ]);
    $own = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->group->id,
        'requested_by_id' => $this->teacher->id,
    ]);

    foreach ([$ofColleague, $ofOtherGroup] as $reference) {
        $this->postJson($this->url, proposalBody('class_session', $this, ['reference_proposal_id' => $reference->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('parameters.reference_proposal_id');
    }

    $this->postJson($this->url, proposalBody('class_session', $this, ['reference_proposal_id' => $own->id]))
        ->assertStatus(202);
});

it('never sends the profile of a student of another group to the AI', function () {
    // A proposal stored before this fix, with a student of another group.
    $proposal = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->group->id,
        'requested_by_id' => $this->teacher->id,
        'type' => AIProposalType::AnnualPlan,
        'status' => AIProposalStatus::Pending,
        'input_parameters' => [
            'curricular_framework_id' => $this->framework->id,
            'subject_id' => $this->subject->id,
            'year' => 2026,
            'student_id' => $this->otherStudent->id,
        ],
    ]);

    $context = Tenancy::forSchool($this->school, fn () => app(BuildProposalContext::class)($proposal));

    expect($context['target_student'])->toBeNull();
});

it('never uses as reference a draft of another teacher', function () {
    $colleague = User::factory()->forSchool($this->school)->teacher()->create();
    $ofColleague = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->group->id,
        'requested_by_id' => $colleague->id,
        'status' => AIProposalStatus::Completed,
        'raw_response' => ['title' => 'COLLEAGUE-DRAFT'],
    ]);
    $proposal = AIProposal::factory()->create([
        'school_id' => $this->school->id,
        'group_id' => $this->group->id,
        'requested_by_id' => $this->teacher->id,
        'type' => AIProposalType::ClassSession,
        'status' => AIProposalStatus::Pending,
        'input_parameters' => ['subject_id' => $this->subject->id, 'focus' => 'x', 'reference_proposal_id' => $ofColleague->id],
    ]);

    $context = Tenancy::forSchool($this->school, fn () => app(BuildProposalContext::class)($proposal));

    expect($context['reference_example'])->toBeNull();
});
