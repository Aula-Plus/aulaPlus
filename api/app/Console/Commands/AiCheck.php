<?php

namespace App\Console\Commands;

use App\Services\AI\AiCall;
use App\Services\AI\AiClient;
use App\Services\AI\AiPricing;
use App\Support\AiProvider;
use Illuminate\Console\Command;

/**
 * Sends one tiny, fixed request to the configured AI provider and prints how
 * it went. Fictitious text only, never school data; never prints the key.
 *
 * Usage: php artisan app:ai-check
 */
class AiCheck extends Command
{
    protected $signature = 'app:ai-check';

    protected $description = 'Check that the configured AI provider answers (one small fixed request)';

    public function handle(AiClient $client): int
    {
        if (! AiProvider::isConfigured()) {
            $this->error('AI provider is not configured.');

            return self::FAILURE;
        }

        $result = $client->send(new AiCall(
            feature: 'check',
            system: 'Answer with one word.',
            userMessage: 'Say OK.',
            maxTokens: 20,
            timeoutSeconds: 30,
        ));

        $cost = AiPricing::estimateUsd($result->provider, $result->model, $result->usage);

        $this->table(['Field', 'Value'], [
            ['provider', $result->provider],
            ['model', $result->model ?? '—'],
            ['outcome', $result->outcome->value],
            ['http status', $result->httpStatus ?? '—'],
            ['latency ms', $result->latencyMs],
            ['input tokens', $result->usage->inputTokens],
            ['output tokens', $result->usage->outputTokens],
            ['estimated cost usd', $cost === null ? '—' : number_format($cost, 6)],
        ]);

        return $result->ok() ? self::SUCCESS : self::FAILURE;
    }
}
