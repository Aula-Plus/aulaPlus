<?php

use App\Actions\AI\BuildProposalContext;
use App\Enums\AIProposalStatus;
use App\Enums\AIProposalType;
use App\Models\AIProposal;
use App\Models\School;
use App\Services\AiEval\EvalSchoolBuilder;
use App\Support\Tenancy;
use Database\Seeders\CurricularFrameworkSeeder;

beforeEach(fn () => $this->seed(CurricularFrameworkSeeder::class));

it('builds the groups, subjects and unit the cases need', function () {
    $eval = app(EvalSchoolBuilder::class)->build();

    expect(array_keys($eval->groups))->toBe(['5a', '5b', '1a', 'i5', '7cb', '8cb', '9cb', '1ems', '3ems'])
        ->and($eval->school->slug)->toBe(EvalSchoolBuilder::SLUG);

    Tenancy::forSchool($eval->school, function () use ($eval) {
        expect($eval->units['u4']->objectives()->count())->toBe(2)
            ->and($eval->teacher->teachesSubjectInGroup($eval->groups['5b'], $eval->subjects['5b.mat']))->toBeTrue()
            ->and($eval->groups['i5']->students()->where('has_therapeutic_companion', true)->count())->toBe(1);

        foreach ($eval->groups as $group) {
            expect($group->students()->count())->toBeGreaterThanOrEqual(8)->toBeLessThanOrEqual(12);
        }
    });
});

it('sends the cases\' accommodations and programs to the AI', function () {
    $eval = app(EvalSchoolBuilder::class)->build();

    $context = Tenancy::forSchool($eval->school, function () use ($eval) {
        $proposal = AIProposal::query()->create([
            'group_id' => $eval->groups['1a']->id,
            'requested_by_id' => $eval->teacher->id,
            'type' => AIProposalType::ClassSession,
            'input_parameters' => ['subject_id' => $eval->subjects['1a.len']->id, 'focus' => 'Sílabas'],
            'status' => AIProposalStatus::Pending,
        ]);

        return app(BuildProposalContext::class)($proposal);
    });

    expect(collect($context['accommodation_input'])->pluck('action')->all())
        ->toContain('Espacio tranquilo, con pocos estímulos', 'Movimiento y material concreto')
        ->and($context['subject_program']['source'])->toBe('school_program_pdf');
});

it('leaves own subjects without a program', function () {
    $eval = app(EvalSchoolBuilder::class)->build();

    $context = Tenancy::forSchool($eval->school, function () use ($eval) {
        $proposal = AIProposal::query()->create([
            'group_id' => $eval->groups['7cb']->id,
            'requested_by_id' => $eval->teacher->id,
            'type' => AIProposalType::ClassSession,
            'input_parameters' => ['subject_id' => $eval->subjects['7cb.ast']->id, 'focus' => 'Fases de la luna'],
            'status' => AIProposalStatus::Pending,
        ]);

        return app(BuildProposalContext::class)($proposal);
    });

    expect($context['subject_program'])->toBeNull();
});

it('rebuilds the same school on a second run', function () {
    app(EvalSchoolBuilder::class)->build();
    $second = app(EvalSchoolBuilder::class)->build();

    expect(School::query()->where('slug', EvalSchoolBuilder::SLUG)->count())->toBe(1)
        ->and($second->groups)->toHaveCount(9)
        ->and(app(EvalSchoolBuilder::class)->existing()?->school->id)->toBe($second->school->id);
});

it('refuses a school it did not build', function () {
    $other = School::factory()->create(['slug' => EvalSchoolBuilder::SLUG]);

    expect(fn () => app(EvalSchoolBuilder::class)->build())->toThrow(RuntimeException::class)
        ->and(School::query()->find($other->id))->not->toBeNull()
        ->and(app(EvalSchoolBuilder::class)->existing())->toBeNull();
});
