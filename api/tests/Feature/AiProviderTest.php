<?php

use App\Models\AnnualPlan;
use App\Models\Group;
use App\Models\School;
use App\Models\User;
use App\Support\AiProvider;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

function bedrockConfig(array $overrides = []): void
{
    config(array_merge([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => 'k',
        'services.bedrock.region' => 'eu-west-1',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ], $overrides));
}

it('defaults to anthropic configured from the anthropic env', function () {
    expect(AiProvider::provider())->toBe('anthropic')
        ->and(AiProvider::model())->toBe('test-model')
        ->and(AiProvider::isConfigured())->toBeTrue();
});

it('uses the bedrock model when the provider is bedrock', function () {
    bedrockConfig();

    expect(AiProvider::model())->toBe('eu.anthropic.claude-sonnet-5-5')
        ->and(AiProvider::isConfigured())->toBeTrue();
});

it('is not configured for bedrock without an api key', function () {
    bedrockConfig(['services.bedrock.api_key' => null]);

    expect(AiProvider::isConfigured())->toBeFalse();
});

it('is not configured for a non-EU bedrock profile', function (string $model, bool $configured) {
    bedrockConfig(['services.bedrock.model' => $model]);

    expect(AiProvider::isConfigured())->toBe($configured);
})->with([
    'us profile' => ['us.anthropic.claude-sonnet-5-5', false],
    'global profile' => ['global.anthropic.claude-sonnet-5-5', false],
    'bare model id' => ['anthropic.claude-sonnet-5-5', false],
    'eu profile arn' => ['arn:aws:bedrock:eu-west-1:123456789012:inference-profile/eu.anthropic.claude-sonnet-5-5', true],
    'us profile arn' => ['arn:aws:bedrock:eu-west-1:123456789012:inference-profile/us.anthropic.claude-sonnet-5-5', false],
]);

it('is not configured for a bedrock region outside the EU', function (?string $region) {
    bedrockConfig(['services.bedrock.region' => $region]);

    expect(AiProvider::isConfigured())->toBeFalse();
})->with([
    'us region' => ['us-east-1'],
    'empty' => [null],
    'host injection' => ['evil.example/x#'],
    'eu prefix only' => ['eu-west-1.evil.example'],
]);

it('is not configured for an unknown provider', function () {
    config(['services.ai.provider' => 'bedrok']);

    expect(AiProvider::isConfigured())->toBeFalse()
        ->and(AiProvider::model())->toBeNull();
});

it('answers 503 when the provider is unknown', function () {
    Queue::fake();
    config(['services.ai.provider' => 'bedrok']);

    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);
    leadGroup($group, $teacher);
    $plan = AnnualPlan::factory()->create([
        'group_id' => $group->id,
        'teacher_id' => $teacher->id,
        'school_id' => $school->id,
    ]);
    Sanctum::actingAs($teacher);

    $this->postJson("/api/v1/groups/{$group->id}/assistant/generate", [
        'type' => 'unit',
        'parameters' => ['annual_plan_id' => $plan->id, 'focus' => 'fracciones'],
    ])->assertStatus(503);

    Queue::assertNothingPushed();
});

it('is configured for bedrock through the task role without an api key', function () {
    bedrockConfig(['services.bedrock.auth' => 'iam', 'services.bedrock.api_key' => null]);

    expect(AiProvider::isConfigured())->toBeTrue()
        ->and(AiProvider::bedrockAuth())->toBe('iam');
});

it('still enforces the EU region and profile with the task role', function (array $overrides) {
    bedrockConfig(['services.bedrock.auth' => 'iam', 'services.bedrock.api_key' => null, ...$overrides]);

    expect(AiProvider::isConfigured())->toBeFalse();
})->with([
    'us region' => [['services.bedrock.region' => 'us-east-1']],
    'us profile' => [['services.bedrock.model' => 'us.anthropic.claude-sonnet-5-5']],
]);

it('is not configured for an unknown bedrock auth mode', function () {
    bedrockConfig(['services.bedrock.auth' => 'iAm']);

    expect(AiProvider::isConfigured())->toBeFalse();
});
