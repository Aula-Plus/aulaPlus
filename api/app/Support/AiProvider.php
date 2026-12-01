<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Which AI provider this environment uses, and whether it is configured.
 *
 * `AI_PROVIDER` picks Anthropic's API directly (`anthropic`, the default) or
 * Claude on Amazon Bedrock in the EU (`bedrock`). Any other value means "no
 * AI": a typo never falls back to a provider nobody chose.
 *
 * An environment may run without AI for a while (no key / model yet). AI
 * features check this before doing anything: the request is refused with a
 * clear 503 instead of queueing work that can only fail, and a job that still
 * runs records an error without calling the API.
 */
final class AiProvider
{
    /** Stored on a generation that ran while the provider was not configured. */
    public const NOT_CONFIGURED = 'The AI provider is not configured.';

    /** Message of the 503 returned when an AI feature is requested. */
    public const UNAVAILABLE = 'The AI assistant is not available right now.';

    public const ANTHROPIC = 'anthropic';

    public const BEDROCK = 'bedrock';

    public const AUTH_API_KEY = 'api_key';

    public const AUTH_IAM = 'iam';

    public static function provider(): string
    {
        return (string) config('services.ai.provider', self::ANTHROPIC);
    }

    public static function model(): ?string
    {
        $model = match (self::provider()) {
            self::ANTHROPIC => config('services.anthropic.model'),
            self::BEDROCK => config('services.bedrock.model'),
            default => null,
        };

        return filled($model) ? (string) $model : null;
    }

    /** How Bedrock requests are authenticated (`BEDROCK_AUTH`). */
    public static function bedrockAuth(): string
    {
        return (string) config('services.bedrock.auth', self::AUTH_API_KEY);
    }

    public static function isConfigured(): bool
    {
        return match (self::provider()) {
            self::ANTHROPIC => filled(config('services.anthropic.key')) && self::model() !== null,
            self::BEDROCK => self::hasBedrockCredentials()
                && self::isEuRegion(config('services.bedrock.region'))
                && self::isEuProfile(self::model()),
            default => false,
        };
    }

    /**
     * An API key must be present in `api_key` mode; in `iam` mode the AWS SDK
     * finds the role's credentials at call time. Any other mode is a typo and
     * means "not configured".
     */
    private static function hasBedrockCredentials(): bool
    {
        return match (self::bedrockAuth()) {
            self::AUTH_API_KEY => filled(config('services.bedrock.api_key')),
            self::AUTH_IAM => true,
            default => false,
        };
    }

    /**
     * Data residency is enforced, not trusted: only an EU cross-region
     * inference profile (its id, or the last segment of its ARN, starts with
     * `eu.`) keeps requests inside the EU. A `us.` or `global.` profile pasted
     * by mistake makes the provider "not configured".
     */
    private static function isEuProfile(?string $model): bool
    {
        return $model !== null && Str::startsWith(Str::afterLast($model, '/'), 'eu.');
    }

    /**
     * The region is part of the endpoint's host: only a plain EU region name
     * (e.g. `eu-west-1`) is accepted, so requests never leave for a non-EU
     * endpoint and the host can't be bent by the env value.
     */
    private static function isEuRegion(mixed $region): bool
    {
        return is_string($region) && preg_match('/^eu-[a-z]+-\d+$/', $region) === 1;
    }
}
