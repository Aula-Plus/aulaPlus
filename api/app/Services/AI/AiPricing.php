<?php

namespace App\Services\AI;

use App\Support\AiProvider;
use Illuminate\Support\Str;

/**
 * Estimated cost of a call in USD, from `services.ai.prices` (Bedrock EU,
 * per million tokens). Only Bedrock calls are priced: Anthropic-direct calls
 * get null rather than a price that is not theirs.
 */
final class AiPricing
{
    private const CACHE_READ_FACTOR = 0.1;

    private const CACHE_WRITE_FACTOR = 1.25;

    public static function estimateUsd(string $provider, ?string $model, AiUsage $usage): ?float
    {
        if ($provider !== AiProvider::BEDROCK || $model === null) {
            return null;
        }

        foreach ((array) config('services.ai.prices', []) as $family => $price) {
            if (! Str::contains($model, (string) $family)) {
                continue;
            }

            $in = (float) $price['input'];
            $out = (float) $price['output'];

            $micros = $usage->inputTokens * $in
                + $usage->outputTokens * $out
                + $usage->cacheReadInputTokens * $in * self::CACHE_READ_FACTOR
                + $usage->cacheCreationInputTokens * $in * self::CACHE_WRITE_FACTOR;

            return round($micros / 1_000_000, 6);
        }

        return null;
    }
}
