<?php

namespace App\Support;

use App\Services\AI\AiCall;
use App\Services\AI\AiClient;
use Illuminate\Database\Eloquent\Model;

/**
 * One call to the AI provider with a system and a user prompt, returning the
 * model's text or null on any failure (unreachable, non-2xx). Sent through
 * AiClient, so it follows `AI_PROVIDER` (Anthropic or Bedrock EU) and leaves a
 * usage record when a subject is given. Never logs the prompts, the key or the
 * response (CLAUDE.md rules 2 and 11). Callers run it inside a queued job,
 * never in the request.
 */
final class AnthropicMessages
{
    /**
     * One attempt, no retries: the whole call (5 s + 70 s) fits in a job's
     * `$timeout` of 80 s, below the queue's `retry_after` (90 s), so a slow
     * call is never handed to a second worker and paid twice (same budget as
     * InterpretReportDocument).
     */
    public const CONNECT_TIMEOUT_SECONDS = 5;

    public const HTTP_TIMEOUT_SECONDS = 70;

    public static function text(
        string $system,
        string $user,
        int $maxTokens = 1024,
        string $feature = 'other',
        ?Model $subject = null,
    ): ?string {
        $result = app(AiClient::class)->send(new AiCall(
            feature: $feature,
            system: $system,
            userMessage: $user,
            maxTokens: $maxTokens,
            timeoutSeconds: self::HTTP_TIMEOUT_SECONDS,
            attempts: 1,
            connectTimeoutSeconds: self::CONNECT_TIMEOUT_SECONDS,
            subject: $subject,
        ));

        return $result->ok() ? $result->text : null;
    }
}
