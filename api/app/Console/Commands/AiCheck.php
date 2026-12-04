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
            // Room for a short thought before the word: Claude 5 models
            // think by default and thinking counts against max_tokens.
            maxTokens: 512,
            timeoutSeconds: 30,
        ));

        // A 200 is not enough: the reply must carry text the jobs can read.
        $answered = $result->ok() && trim((string) $result->text) !== '';

        $cost = AiPricing::estimateUsd($result->provider, $result->model, $result->usage);

        $this->table(['Field', 'Value'], [
            ['provider', $result->provider],
            ['model', $result->model ?? '—'],
            ['outcome', $result->outcome->value],
            ['http status', $result->httpStatus ?? '—'],
            ['stop reason', $result->stopReason ?? '—'],
            ['text received', $answered ? 'yes' : 'no'],
            ['latency ms', $result->latencyMs],
            ['input tokens', $result->usage->inputTokens],
            ['output tokens', $result->usage->outputTokens],
            ['estimated cost usd', $cost === null ? '—' : number_format($cost, 6)],
        ]);

        return $answered ? self::SUCCESS : self::FAILURE;
    }
}
