<?php

namespace App\Console\Commands;

use App\Enums\AiCallOutcome;
use App\Models\AiUsageRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * AI usage of the last N days across all schools, per provider, model,
 * feature and instruction version: calls, errors, tokens, estimated cost and average latency.
 *
 * Usage: php artisan app:ai-usage --days=7
 */
class AiUsage extends Command
{
    protected $signature = 'app:ai-usage {--days=7 : How many days back to include}';

    protected $description = 'Summarise AI calls, tokens and estimated cost per provider, model and feature';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $rows = AiUsageRecord::withoutGlobalScopes()
            ->where('created_at', '>=', now()->subDays($days))
            ->groupBy('provider', 'model', 'feature', 'prompt_version')
            ->orderBy('provider')->orderBy('model')->orderBy('feature')->orderBy('prompt_version')
            ->select([
                'provider',
                'model',
                'feature',
                'prompt_version',
                DB::raw('COUNT(*) as calls'),
                DB::raw("SUM(CASE WHEN outcome <> '".AiCallOutcome::Ok->value."' THEN 1 ELSE 0 END) as errors"),
                DB::raw('SUM(input_tokens) as input_tokens'),
                DB::raw('SUM(output_tokens) as output_tokens'),
                DB::raw('SUM(estimated_cost_usd) as cost'),
                DB::raw('AVG(latency_ms) as avg_latency'),
            ])
            ->toBase()
            ->get();

        if ($rows->isEmpty()) {
            $this->info("No AI calls in the last {$days} days.");

            return self::SUCCESS;
        }

        $this->table(
            ['Provider', 'Model', 'Feature', 'Version', 'Calls', 'Errors', 'Input tokens', 'Output tokens', 'Est. cost USD', 'Avg latency ms'],
            $rows->map(fn ($row) => [
                $row->provider,
                $row->model ?? '—',
                $row->feature,
                $row->prompt_version ?? '—',
                (int) $row->calls,
                (int) $row->errors,
                (int) $row->input_tokens,
                (int) $row->output_tokens,
                $row->cost === null ? '—' : number_format((float) $row->cost, 4),
                (int) round((float) $row->avg_latency),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
