<?php

use App\Enums\AiCallOutcome;
use App\Models\AiUsageRecord;
use App\Models\School;
use Illuminate\Support\Facades\Http;

function usageRow(School $school, array $attributes): AiUsageRecord
{
    return AiUsageRecord::withoutGlobalScopes()->create([
        'school_id' => $school->id,
        'provider' => 'bedrock',
        'model' => 'eu.anthropic.claude-sonnet-5-5',
        'outcome' => AiCallOutcome::Ok,
        'latency_ms' => 1000,
        ...$attributes,
    ]);
}

it('checks the configured provider', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'OK']],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ], 200)]);

    $this->artisan('app:ai-check')
        ->expectsOutputToContain('anthropic')
        ->expectsOutputToContain('test-model')
        ->expectsOutputToContain('ok')
        ->assertExitCode(0);

    Http::assertSent(fn ($request) => $request['messages'][0]['content'] === 'Say OK.');
    expect(AiUsageRecord::withoutGlobalScopes()->count())->toBe(0);
});

it('fails the check when the provider answers an error', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'forbidden'], 403)]);

    $this->artisan('app:ai-check')
        ->expectsOutputToContain('403')
        ->assertExitCode(1);
});

it('fails the check when the reply carries no text', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']],
        'stop_reason' => 'max_tokens',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 512],
    ], 200)]);

    $this->artisan('app:ai-check')
        ->expectsOutputToContain('max_tokens')
        ->assertExitCode(1);
});

it('fails the check without calling when not configured', function () {
    config(['services.ai.provider' => 'bedrok']);
    Http::fake();

    $this->artisan('app:ai-check')
        ->expectsOutputToContain('AI provider is not configured.')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

it('never prints the key', function () {
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => 'KEY-MARK',
        'services.bedrock.region' => 'eu-west-1',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]);
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response([
        'content' => [['type' => 'text', 'text' => 'OK']],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ], 200)]);

    $this->artisan('app:ai-check')
        ->doesntExpectOutputToContain('KEY-MARK')
        ->assertExitCode(0);
});

it('summarises usage per model and feature', function () {
    $school = School::factory()->create();
    usageRow($school, ['feature' => 'proposal.class_session', 'input_tokens' => 1000, 'output_tokens' => 200, 'estimated_cost_usd' => 0.0044]);
    usageRow($school, ['feature' => 'proposal.class_session', 'input_tokens' => 1000, 'output_tokens' => 200, 'estimated_cost_usd' => 0.0044]);
    usageRow($school, ['feature' => 'report_interpretation', 'outcome' => AiCallOutcome::HttpError, 'http_status' => 429]);
    $old = usageRow($school, ['feature' => 'proposal.unit']);
    $old->forceFill(['created_at' => now()->subDays(10)])->save();

    $this->artisan('app:ai-usage', ['--days' => 7])
        ->expectsTable(
            ['Provider', 'Model', 'Feature', 'Version', 'Calls', 'Errors', 'Input tokens', 'Output tokens', 'Est. cost USD', 'Avg latency ms'],
            [
                ['bedrock', 'eu.anthropic.claude-sonnet-5-5', 'proposal.class_session', '—', 2, 0, 2000, 400, '0.0088', 1000],
                ['bedrock', 'eu.anthropic.claude-sonnet-5-5', 'report_interpretation', '—', 1, 1, 0, 0, '—', 1000],
            ],
        )
        ->doesntExpectOutputToContain('proposal.unit')
        ->assertExitCode(0);
});

it('says so when there are no AI calls', function () {
    $this->artisan('app:ai-usage', ['--days' => 3])
        ->expectsOutput('No AI calls in the last 3 days.')
        ->assertExitCode(0);
});

it('summarises usage per instruction version', function () {
    $school = School::factory()->create();
    usageRow($school, ['feature' => 'proposal.class_session', 'prompt_version' => 'aaaaaaaaaaaa', 'input_tokens' => 100]);
    usageRow($school, ['feature' => 'proposal.class_session', 'prompt_version' => 'bbbbbbbbbbbb', 'input_tokens' => 300]);

    $this->artisan('app:ai-usage', ['--days' => 7])
        ->expectsTable(
            ['Provider', 'Model', 'Feature', 'Version', 'Calls', 'Errors', 'Input tokens', 'Output tokens', 'Est. cost USD', 'Avg latency ms'],
            [
                ['bedrock', 'eu.anthropic.claude-sonnet-5-5', 'proposal.class_session', 'aaaaaaaaaaaa', 1, 0, 100, 0, '—', 1000],
                ['bedrock', 'eu.anthropic.claude-sonnet-5-5', 'proposal.class_session', 'bbbbbbbbbbbb', 1, 0, 300, 0, '—', 1000],
            ],
        )
        ->assertExitCode(0);
});
