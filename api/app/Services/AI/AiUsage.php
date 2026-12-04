<?php

namespace App\Services\AI;

/** Token counts the provider reported for one call (0 when missing). */
final readonly class AiUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheCreationInputTokens = 0,
        public int $cacheReadInputTokens = 0,
    ) {}

    /** Reads the `usage` object of a Messages response; anything missing or not an int counts as 0. */
    public static function fromResponse(mixed $usage): self
    {
        $count = static fn (string $key): int => is_array($usage) && is_int($usage[$key] ?? null) ? $usage[$key] : 0;

        return new self(
            $count('input_tokens'),
            $count('output_tokens'),
            $count('cache_creation_input_tokens'),
            $count('cache_read_input_tokens'),
        );
    }
}
