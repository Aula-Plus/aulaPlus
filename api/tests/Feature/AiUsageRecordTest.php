<?php

use App\Enums\AiCallOutcome;
use App\Enums\AIProposalStatus;
use App\Enums\AIProposalType;
use App\Jobs\GenerateAIProposalJob;
use App\Models\AIProposal;
use App\Models\AiUsageRecord;
use App\Models\Group;
use App\Models\School;
use App\Models\User;
use App\Services\AI\AiCall;
use App\Services\AI\AiCallResult;
use App\Services\AI\AiClient;
use App\Services\AI\AiInstructions;
use App\Services\AI\AiPricing;
use App\Services\AI\AiUsage;
use App\Support\AnthropicMessages;
use App\Support\Tenancy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function usageProposal(): AIProposal
{
    $school = School::factory()->create();
    $teacher = User::factory()->forSchool($school)->teacher()->create();
    $group = Group::factory()->create(['school_id' => $school->id]);

    return AIProposal::factory()->create([
        'group_id' => $group->id,
        'requested_by_id' => $teacher->id,
        'type' => AIProposalType::Unit,
        'input_parameters' => ['focus' => 'x'],
        'status' => AIProposalStatus::Pending,
    ]);
}

function sendFor(AIProposal $proposal, array $overrides = []): AiCallResult
{
    return Tenancy::forSchool($proposal->school, fn () => app(AiClient::class)->send(new AiCall(...array_merge([
        'feature' => 'proposal.'.$proposal->type->value,
        'system' => 'system',
        'userMessage' => 'user',
        'maxTokens' => 100,
        'timeoutSeconds' => 10,
        'subject' => $proposal,
    ], $overrides))));
}

it('estimates the cost from the model family', function () {
    $sonnet = 'eu.anthropic.claude-sonnet-5-5';

    expect(AiPricing::estimateUsd('bedrock', $sonnet, new AiUsage(1_000_000, 100_000)))->toBe(3.3)
        ->and(AiPricing::estimateUsd('bedrock', 'eu.anthropic.claude-haiku-5-5', new AiUsage(1_000_000, 1_000_000)))->toBe(0.66)
        ->and(AiPricing::estimateUsd('bedrock', $sonnet, new AiUsage(0, 0, 1_000_000, 1_000_000)))->toBe(2.97)
        ->and(AiPricing::estimateUsd('bedrock', 'test-model', new AiUsage(1000, 1000)))->toBeNull()
        ->and(AiPricing::estimateUsd('bedrock', null, new AiUsage(1000, 1000)))->toBeNull()
        ->and(AiPricing::estimateUsd('anthropic', $sonnet, new AiUsage(1000, 1000)))->toBeNull();
});

it('records one usage row for a call with a subject', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'ok']],
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 300],
    ], 200)]);
    $proposal = usageProposal();

    sendFor($proposal);

    $records = AiUsageRecord::withoutGlobalScopes()->get();
    expect($records)->toHaveCount(1);

    $record = $records->first();
    expect($record->feature)->toBe('proposal.unit')
        ->and($record->subject_id)->toBe($proposal->id)
        ->and($record->subject_type)->toBe($proposal->getMorphClass())
        ->and($record->school_id)->toBe($proposal->school_id)
        ->and($record->provider)->toBe('anthropic')
        ->and($record->model)->toBe('test-model')
        ->and($record->outcome)->toBe(AiCallOutcome::Ok)
        ->and($record->http_status)->toBe(200)
        ->and($record->input_tokens)->toBe(1200)
        ->and($record->output_tokens)->toBe(300)
        ->and($record->estimated_cost_usd)->toBeNull()
        ->and($record->latency_ms)->toBeGreaterThanOrEqual(0);
});

it('prices bedrock calls in the usage row', function () {
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => 'k',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]);
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'ok']],
        'usage' => ['input_tokens' => 1_000_000, 'output_tokens' => 100_000],
    ], 200)]);

    sendFor(usageProposal());

    expect((float) AiUsageRecord::withoutGlobalScopes()->first()->estimated_cost_usd)->toBe(3.3);
});

it('records failed calls with their status', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'boom'], 500)]);
    sendFor(usageProposal());

    $failed = AiUsageRecord::withoutGlobalScopes()->latest('id')->first();
    expect($failed->outcome)->toBe(AiCallOutcome::HttpError)
        ->and($failed->http_status)->toBe(500);

    Http::fake(fn () => throw new ConnectionException('timed out'));
    sendFor(usageProposal());

    $unreachable = AiUsageRecord::withoutGlobalScopes()->latest('id')->first();
    expect($unreachable->outcome)->toBe(AiCallOutcome::Unreachable)
        ->and($unreachable->http_status)->toBeNull();
});

it('records zero tokens when the response has no usage', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']]], 200)]);

    $result = sendFor(usageProposal());

    $record = AiUsageRecord::withoutGlobalScopes()->first();
    expect($result->ok())->toBeTrue()
        ->and($record->input_tokens)->toBe(0)
        ->and($record->output_tokens)->toBe(0)
        ->and($record->cache_creation_input_tokens)->toBe(0)
        ->and($record->cache_read_input_tokens)->toBe(0);
});

it('records nothing for a call without a subject', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']]], 200)]);

    sendFor(usageProposal(), ['subject' => null]);

    expect(AiUsageRecord::withoutGlobalScopes()->count())->toBe(0);
});

it('stores no content in the usage record', function () {
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => 'KEY-MARK',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]);
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'RESPONSE-MARK']],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ], 200)]);

    sendFor(usageProposal(), ['system' => 'SYSTEM-MARK', 'userMessage' => 'USER-MARK']);

    $row = json_encode(DB::table('ai_usage_records')->first());
    foreach (['SYSTEM-MARK', 'USER-MARK', 'RESPONSE-MARK', 'KEY-MARK'] as $mark) {
        expect($row)->not->toContain($mark);
    }
});

it('keeps each school to its own usage records', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']]], 200)]);
    $a = usageProposal();
    $b = usageProposal();

    sendFor($a);
    sendFor($a);
    sendFor($b);

    $count = Tenancy::forSchool($a->school, fn () => AiUsageRecord::count());

    expect($count)->toBe(2)
        ->and(AiUsageRecord::withoutGlobalScopes()->count())->toBe(3);
});

it('records why the reply stopped', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'hola']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ], 200)]);
    $proposal = usageProposal();

    Tenancy::forSchool($proposal->school, fn () => app(AiClient::class)->send(new AiCall(
        feature: 'proposal.unit', system: 's', userMessage: 'u', maxTokens: 100, timeoutSeconds: 10, subject: $proposal,
    )));

    expect(AiUsageRecord::withoutGlobalScopes()->sole()->stop_reason)->toBe('end_turn');
});

it('records the instruction version of a proposal call', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => json_encode([
            'name' => 'Fracciones', 'suggested_position' => 1, 'suggested_start_date' => '2026-03-01',
            'suggested_end_date' => '2026-04-01', 'suggested_curricular_items' => [], 'sessions' => [],
        ])]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ], 200)]);
    $proposal = usageProposal();

    GenerateAIProposalJob::dispatchSync($proposal);

    $version = AiUsageRecord::withoutGlobalScopes()->sole()->prompt_version;
    expect($version)->toBe(app(AiInstructions::class)->version())
        ->and($version)->toHaveLength(12);
});

it('records no version for calls without one', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']]], 200)]);
    $proposal = usageProposal();

    Tenancy::forSchool($proposal->school, fn () => AnthropicMessages::text('system', 'user', subject: $proposal));

    expect(AiUsageRecord::withoutGlobalScopes()->sole()->prompt_version)->toBeNull();
});
