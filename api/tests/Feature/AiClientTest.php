<?php

use App\Enums\AiCallOutcome;
use App\Services\AI\AiCall;
use App\Services\AI\AiClient;
use App\Services\AI\BedrockRequestSigner;
use Aws\Credentials\CredentialProvider;
use Aws\Credentials\Credentials;
use Aws\Exception\CredentialsException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function clientCall(array $overrides = []): AiCall
{
    return new AiCall(...array_merge([
        'feature' => 'check',
        'system' => 'system prompt',
        'userMessage' => 'user prompt',
        'maxTokens' => 100,
        'timeoutSeconds' => 10,
    ], $overrides));
}

function useBedrock(string $model = 'eu.anthropic.claude-sonnet-5-5', string $key = 'bedrock-test-key'): void
{
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => $key,
        'services.bedrock.region' => 'eu-west-1',
        'services.bedrock.model' => $model,
    ]);
}

function messagesReply(string $text = 'hola', ?array $usage = ['input_tokens' => 12, 'output_tokens' => 5]): array
{
    return array_filter([
        'content' => [['type' => 'text', 'text' => $text]],
        'usage' => $usage,
    ], fn ($value) => $value !== null);
}

it('sends the anthropic request as the jobs do today', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(messagesReply(), 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()
        ->and($result->text)->toBe('hola')
        ->and($result->usage->inputTokens)->toBe(12)
        ->and($result->usage->outputTokens)->toBe(5)
        ->and($result->provider)->toBe('anthropic')
        ->and($result->model)->toBe('test-model');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.anthropic.com/v1/messages'
        && $request->hasHeader('x-api-key', 'test-key')
        && $request->hasHeader('anthropic-version', '2023-06-01')
        && $request['model'] === 'test-model'
        && $request['max_tokens'] === 100
        && $request['system'] === 'system prompt'
        && $request['messages'] === [['role' => 'user', 'content' => 'user prompt']]);
});

it('sends the bedrock request with a bearer key and no model in the body', function () {
    useBedrock();
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(messagesReply(), 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()
        ->and($result->provider)->toBe('bedrock')
        ->and($result->model)->toBe('eu.anthropic.claude-sonnet-5-5');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://bedrock-runtime.eu-west-1.amazonaws.com/model/eu.anthropic.claude-sonnet-5-5/invoke'
        && $request->hasHeader('Authorization', 'Bearer bedrock-test-key')
        && $request['anthropic_version'] === 'bedrock-2023-05-31'
        && ! isset($request['model'])
        && $request['system'] === 'system prompt'
        && $request['messages'][0]['content'] === 'user prompt');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'));
});

it('encodes the bedrock model id in the path', function () {
    useBedrock('eu.anthropic.claude-haiku-5-5-v1:0');
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(messagesReply(), 200)]);

    app(AiClient::class)->send(clientCall());

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/model/eu.anthropic.claude-haiku-5-5-v1%3A0/invoke'));
});

it('retries the given number of attempts on a connection error', function (int $attempts) {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new ConnectionException('timed out');
    });

    $result = app(AiClient::class)->send(clientCall(['attempts' => $attempts, 'retryBackoffMs' => 0]));

    expect($calls)->toBe($attempts)
        ->and($result->outcome)->toBe(AiCallOutcome::Unreachable)
        ->and($result->httpStatus)->toBeNull()
        ->and($result->text)->toBeNull();
})->with([3, 1]);

it('returns the http status on a failed response', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'slow down'], 429)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->outcome)->toBe(AiCallOutcome::HttpError)
        ->and($result->httpStatus)->toBe(429)
        ->and($result->text)->toBeNull();
});

it('never puts the api key in the result', function () {
    useBedrock(key: 'secret-xyz');
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(['message' => 'secret-xyz'], 500)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->httpStatus)->toBe(500)
        ->and(str_contains(serialize($result), 'secret-xyz'))->toBeFalse();
});

it('sends nothing when the provider is not configured', function (array $config) {
    config(['services.anthropic.key' => 'test-key', ...$config]);
    Http::fake();

    $result = app(AiClient::class)->send(clientCall());

    expect($result->outcome)->toBe(AiCallOutcome::NotConfigured)
        ->and($result->ok())->toBeFalse();
    Http::assertNothingSent();
})->with([
    'unknown provider' => [['services.ai.provider' => 'bedrok']],
    'non-EU region' => [[
        'services.ai.provider' => 'bedrock',
        'services.bedrock.api_key' => 'k',
        'services.bedrock.region' => 'us-east-1',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]],
]);

it('reads the first text block when the reply starts with thinking', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => 'hola'],
        ],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 12, 'output_tokens' => 40],
    ], 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()
        ->and($result->text)->toBe('hola')
        ->and($result->stopReason)->toBe('end_turn');
});

it('has no text when the reply has only thinking', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']],
        'stop_reason' => 'end_turn',
    ], 200)]);

    expect(app(AiClient::class)->send(clientCall())->text)->toBeNull();
});

it('drops the text of a reply that did not finish', function (string $stopReason) {
    Http::fake(['api.anthropic.com/*' => Http::response([
        ...messagesReply('{"name": "Unidad'),
        'stop_reason' => $stopReason,
    ], 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()
        ->and($result->text)->toBeNull()
        ->and($result->stopReason)->toBe($stopReason);
})->with(['max_tokens', 'refusal']);

it('sends no output_config by default', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(messagesReply(), 200)]);

    app(AiClient::class)->send(clientCall());

    Http::assertSent(fn (Request $request) => ! isset($request['output_config']));
});

it('sends the configured effort', function (string $provider) {
    match ($provider) {
        'bedrock' => useBedrock(),
        'bedrock-iam' => useBedrockRole(),
        default => null,
    };
    config(['services.ai.effort' => 'low']);
    Http::fake(['*' => Http::response(messagesReply(), 200)]);

    app(AiClient::class)->send(clientCall());

    Http::assertSent(fn (Request $request) => $request['output_config']['effort'] === 'low'
        && ! isset($request['thinking']));
})->with(['anthropic', 'bedrock', 'bedrock-iam']);

it('ignores an effort value outside the allowed list', function () {
    config(['services.ai.effort' => 'turbo']);
    Http::fake(['api.anthropic.com/*' => Http::response(messagesReply(), 200)]);

    app(AiClient::class)->send(clientCall());

    Http::assertSent(fn (Request $request) => ! isset($request['output_config']));
});

function useBedrockRole(?Closure $credentials = null): void
{
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.auth' => 'iam',
        'services.bedrock.api_key' => null,
        'services.bedrock.region' => 'eu-west-1',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]);
    app()->instance(BedrockRequestSigner::class, new BedrockRequestSigner(
        $credentials ?? CredentialProvider::fromCredentials(new Credentials('AKIDEXAMPLE', 'test-secret', 'test-session-token')),
    ));
}

it('signs the bedrock request with sigv4 when using the task role', function () {
    useBedrockRole();
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(messagesReply(), 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()->and($result->provider)->toBe('bedrock');

    Http::assertSent(function (Request $request) {
        $authorization = $request->header('Authorization')[0] ?? '';

        return $request->url() === 'https://bedrock-runtime.eu-west-1.amazonaws.com/model/eu.anthropic.claude-sonnet-5-5/invoke'
            && ! str_contains($authorization, 'Bearer')
            && str_starts_with($authorization, 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/')
            && str_contains($authorization, '/eu-west-1/bedrock/aws4_request')
            && $request->hasHeader('X-Amz-Date')
            && $request->hasHeader('X-Amz-Security-Token', 'test-session-token')
            && $request['anthropic_version'] === 'bedrock-2023-05-31';
    });
});

it('never puts the role credentials in the result', function () {
    useBedrockRole();
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(['message' => 'denied'], 403)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->httpStatus)->toBe(403)
        ->and(str_contains(serialize($result), 'test-secret'))->toBeFalse()
        ->and(str_contains(serialize($result), 'test-session-token'))->toBeFalse();
});

it('reports unreachable when the role credentials cannot be loaded', function () {
    useBedrockRole(fn () => Create::rejectionFor(new CredentialsException('no credentials')));
    Http::fake();
    Log::spy();

    $result = app(AiClient::class)->send(clientCall());

    expect($result->outcome)->toBe(AiCallOutcome::Unreachable)
        ->and($result->text)->toBeNull();
    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->with('ai.credentials_unavailable', ['feature' => 'check', 'error' => CredentialsException::class]);
});
