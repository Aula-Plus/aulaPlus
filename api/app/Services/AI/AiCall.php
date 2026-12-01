<?php

namespace App\Services\AI;

use Illuminate\Database\Eloquent\Model;

/**
 * One request to the AI provider: the prompts, the limits and the retry
 * policy of the caller. `$feature` is a short code for the usage log
 * (`proposal.<type>`, `report_interpretation`, `check`, …); `$subject` is the
 * record the call works for (a usage record is written only when it is set);
 * `$promptVersion` is the instruction set version the prompt came from
 * (AiInstructions::version()), when it came from one.
 */
final readonly class AiCall
{
    public function __construct(
        public string $feature,
        public string $system,
        public string $userMessage,
        public int $maxTokens,
        public int $timeoutSeconds,
        public int $attempts = 1,
        public int $retryBackoffMs = 1000,
        public ?int $connectTimeoutSeconds = null,
        public ?Model $subject = null,
        public ?string $promptVersion = null,
    ) {}
}
