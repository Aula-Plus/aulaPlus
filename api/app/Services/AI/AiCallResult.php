<?php

namespace App\Services\AI;

use App\Enums\AiCallOutcome;

/** What came back from one AiClient::send(): outcome, text, status and usage. Never the key. */
final readonly class AiCallResult
{
    public function __construct(
        public AiCallOutcome $outcome,
        public ?string $text,
        public ?int $httpStatus,
        public AiUsage $usage,
        public int $latencyMs,
        public string $provider,
        public ?string $model,
        public ?string $stopReason = null,
    ) {}

    public function ok(): bool
    {
        return $this->outcome === AiCallOutcome::Ok;
    }
}
