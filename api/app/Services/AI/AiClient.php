<?php

namespace App\Services\AI;

use App\Enums\AiCallOutcome;
use App\Models\AiUsageRecord;
use App\Support\AiProvider;
use Aws\Exception\CredentialsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * The one place that calls the AI provider (Anthropic's Messages API or
 * Claude on Amazon Bedrock, by `AI_PROVIDER`). Callers keep their prompts,
 * parsing and error messages; this class only sends and reports.
 *
 * Bedrock is reached with plain HTTP, authenticated either by a Bedrock API
 * key (bearer token, `BEDROCK_AUTH=api_key`) or by SigV4 with the
 * environment's AWS role (`BEDROCK_AUTH=iam`, production): same Messages body
 * without `model` and with Bedrock's `anthropic_version`; the response has the
 * same shape as Anthropic's.
 *
 * When the call has a subject, one AiUsageRecord is written with counts and
 * ids only — never prompts, responses or keys (CLAUDE.md rules 2 and 11).
 * This class never logs the request or the response.
 */
class AiClient
{
    public const ANTHROPIC_ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public const ANTHROPIC_VERSION = '2023-06-01';

    public const BEDROCK_ANTHROPIC_VERSION = 'bedrock-2023-05-31';

    /**
     * A reply cut at max_tokens or refused carries no usable answer: its text
     * is dropped, so the callers treat it as an invalid response.
     */
    public const INCOMPLETE_STOP_REASONS = ['max_tokens', 'refusal'];

    /** Values accepted for `services.ai.effort` (top-level `output_config.effort`). */
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    public function send(AiCall $call): AiCallResult
    {
        $provider = AiProvider::provider();
        $model = AiProvider::model();

        // Callers check this first; enforced here too so no call can reach
        // a provider nobody configured (an unknown AI_PROVIDER, a non-EU
        // Bedrock region or profile).
        if (! AiProvider::isConfigured()) {
            $result = new AiCallResult(AiCallOutcome::NotConfigured, null, null, new AiUsage, 0, $provider, $model);
            $this->record($call, $result);

            return $result;
        }

        $messages = [['role' => 'user', 'content' => $call->userMessage]];

        [$request, $url, $body] = $provider === AiProvider::BEDROCK
            ? [
                $this->bedrockRequest(),
                sprintf(
                    'https://bedrock-runtime.%s.amazonaws.com/model/%s/invoke',
                    config('services.bedrock.region'),
                    rawurlencode((string) $model),
                ),
                [
                    'anthropic_version' => self::BEDROCK_ANTHROPIC_VERSION,
                    'max_tokens' => $call->maxTokens,
                    'system' => $call->system,
                    'messages' => $messages,
                ],
            ]
            : [
                Http::withHeaders([
                    'x-api-key' => (string) config('services.anthropic.key'),
                    'anthropic-version' => self::ANTHROPIC_VERSION,
                    'content-type' => 'application/json',
                ]),
                self::ANTHROPIC_ENDPOINT,
                [
                    'model' => $model,
                    'max_tokens' => $call->maxTokens,
                    'system' => $call->system,
                    'messages' => $messages,
                ],
            ];

        // Optional reasoning effort (AI_EFFORT). Unset or unknown: nothing is
        // sent and the model uses its default.
        $effort = config('services.ai.effort');
        if (in_array($effort, self::EFFORTS, true)) {
            $body['output_config'] = ['effort' => $effort];
        }

        $started = hrtime(true);

        try {
            $response = $this->configure($request, $call)->post($url, $body);
            $result = $this->fromResponse($response, $provider, $model, $started);
        } catch (ConnectionException) {
            $result = new AiCallResult(AiCallOutcome::Unreachable, null, null, new AiUsage, $this->elapsedMs($started), $provider, $model);
        } catch (CredentialsException $e) {
            // Class name only: the message could carry credential material.
            Log::warning('ai.credentials_unavailable', ['feature' => $call->feature, 'error' => $e::class]);
            $result = new AiCallResult(AiCallOutcome::Unreachable, null, null, new AiUsage, $this->elapsedMs($started), $provider, $model);
        }

        $this->record($call, $result);

        return $result;
    }

    /**
     * The Bedrock request, authenticated per `BEDROCK_AUTH`. With the role,
     * the signature is computed at send time over the final body, so each
     * retry is signed afresh.
     */
    private function bedrockRequest(): PendingRequest
    {
        $request = Http::withHeaders(['content-type' => 'application/json', 'accept' => 'application/json']);

        if (AiProvider::bedrockAuth() === AiProvider::AUTH_IAM) {
            $region = (string) config('services.bedrock.region');

            return $request->withRequestMiddleware(
                fn (RequestInterface $outgoing) => app(BedrockRequestSigner::class)->sign($outgoing, $region),
            );
        }

        return $request->withToken((string) config('services.bedrock.api_key'));
    }

    private function configure(PendingRequest $request, AiCall $call): PendingRequest
    {
        if ($call->connectTimeoutSeconds !== null) {
            $request->connectTimeout($call->connectTimeoutSeconds);
        }

        $request->timeout($call->timeoutSeconds);

        if ($call->attempts > 1) {
            $request->retry($call->attempts, $call->retryBackoffMs, throw: false);
        }

        return $request;
    }

    private function fromResponse(Response $response, string $provider, ?string $model, int $started): AiCallResult
    {
        $latency = $this->elapsedMs($started);

        if ($response->failed()) {
            return new AiCallResult(AiCallOutcome::HttpError, null, $response->status(), new AiUsage, $latency, $provider, $model);
        }

        $stopReason = $response->json('stop_reason');
        $stopReason = is_string($stopReason) ? $stopReason : null;

        return new AiCallResult(
            AiCallOutcome::Ok,
            in_array($stopReason, self::INCOMPLETE_STOP_REASONS, true) ? null : $this->textOf($response->json('content')),
            $response->status(),
            AiUsage::fromResponse($response->json('usage')),
            $latency,
            $provider,
            $model,
            $stopReason,
        );
    }

    /**
     * The text of the first `text` block. Models from Claude 5 on think by
     * default when the request sends no `thinking` field, so the reply can
     * start with a `thinking` block (empty under the default display): the
     * first block is not always the answer.
     */
    private function textOf(mixed $content): ?string
    {
        if (! is_array($content)) {
            return null;
        }

        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                return $block['text'];
            }
        }

        return null;
    }

    /**
     * One usage row per call with a subject. A failure here never changes the
     * result nor repeats the call. The insert runs in its own transaction, a
     * savepoint when the caller already has one open, so a failed insert on
     * PostgreSQL rolls back only itself and never aborts the caller's work.
     */
    private function record(AiCall $call, AiCallResult $result): void
    {
        if ($call->subject === null) {
            return;
        }

        try {
            DB::transaction(fn () => AiUsageRecord::query()->create([
                'school_id' => $call->subject->getAttribute('school_id'),
                'feature' => $call->feature,
                'prompt_version' => $call->promptVersion,
                'subject_type' => $call->subject->getMorphClass(),
                'subject_id' => $call->subject->getKey(),
                'provider' => $result->provider,
                'model' => $result->model,
                'outcome' => $result->outcome,
                'http_status' => $result->httpStatus,
                'stop_reason' => $result->stopReason,
                'input_tokens' => $result->usage->inputTokens,
                'output_tokens' => $result->usage->outputTokens,
                'cache_creation_input_tokens' => $result->usage->cacheCreationInputTokens,
                'cache_read_input_tokens' => $result->usage->cacheReadInputTokens,
                'estimated_cost_usd' => AiPricing::estimateUsd($result->provider, $result->model, $result->usage),
                'latency_ms' => $result->latencyMs,
            ]));
        } catch (Throwable $e) {
            Log::warning('ai.usage_record_failed', ['feature' => $call->feature, 'error' => $e::class]);
        }
    }

    private function elapsedMs(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
