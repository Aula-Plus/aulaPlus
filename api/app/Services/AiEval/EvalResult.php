<?php

namespace App\Services\AiEval;

/**
 * How one case went in one variant. `draft` is the proposal's draft (only
 * for the eval output folder, never logged); `flags` are Spanish notes for
 * the reviewers' summary (echoes, counts, cut replies).
 */
final readonly class EvalResult
{
    public const COMPLETED = 'completed';

    public const ERROR = 'error';

    public const SKIPPED = 'skipped';

    /**
     * @param  array<string, mixed>|null  $draft
     * @param  list<string>  $flags
     */
    public function __construct(
        public string $caseId,
        public string $variant,
        public string $status,
        public ?int $proposalId = null,
        public ?string $error = null,
        public ?array $draft = null,
        public ?string $stopReason = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?float $costUsd = null,
        public ?int $latencyMs = null,
        public bool $nameLeak = false,
        public array $flags = [],
        public ?string $promptVersion = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
