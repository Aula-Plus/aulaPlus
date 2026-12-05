<?php

namespace App\Console\Commands;

use App\Services\AiEval\AiEvalReport;
use App\Services\AiEval\AiEvalRunner;
use App\Services\AiEval\EvalResult;
use App\Services\AiEval\EvalSchoolBuilder;
use App\Services\AiEval\EvalVariant;
use App\Support\AiProvider;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Runs the 14 evaluation cases (ClickUp 1dfd3mc6exg) through the app's own
 * proposal path, in a fictitious school, with each variant (model, effort,
 * instruction set), and writes the output folder (AiEvalReport).
 *
 * Fictitious data only: it never touches a real school (EvalSchoolBuilder
 * refuses a school it did not build) and always refuses production.
 * It prints progress and totals, never prompts, drafts or keys.
 *
 * Example:
 *   php artisan app:ai-eval --fresh \
 *     --variant="sonnet,<Sonnet id>,default,candidate" \
 *     --variant="haiku,<Haiku id>,default,candidate"
 */
class AiEval extends Command
{
    protected $signature = 'app:ai-eval
        {--variant=* : label,model,effort,instructions (effort: default, low, medium, high, xhigh or max)}
        {--cases= : comma-separated case ids, default all}
        {--seed=20261201 : seed of the answer order in blind.html}
        {--out= : output folder, default storage/app/ai-eval/<YmdHis>}
        {--fresh : rebuild the evaluation school first}';

    protected $description = 'Run the 14 AI evaluation cases with each variant and write the review files';

    public function handle(AiEvalRunner $runner, AiEvalReport $report, EvalSchoolBuilder $builder): int
    {
        // Staging or local only (decision of 29/11): never in production, so
        // the fictitious school is never created in the real database.
        if (app()->environment('production')) {
            $this->error('This environment is production. The evaluation only runs in staging or local.');

            return self::FAILURE;
        }

        if (! AiProvider::isConfigured()) {
            $this->error('AI provider is not configured.');

            return self::FAILURE;
        }

        if ($this->option('variant') === []) {
            $this->error('Pass at least one --variant=label,model,effort,instructions.');

            return self::FAILURE;
        }

        try {
            $variants = array_map(EvalVariant::fromOption(...), $this->option('variant'));
            $labels = array_map(fn (EvalVariant $v) => $v->label, $variants);
            if (count($labels) !== count(array_unique($labels))) {
                throw new InvalidArgumentException('Variant labels must be different.');
            }
            $caseIds = $this->option('cases') === null ? [] : array_values(array_filter(array_map('trim', explode(',', (string) $this->option('cases')))));

            $runner->assertSetsExist($variants);

            $school = $this->option('fresh') ? null : $builder->existing();
            if ($school === null) {
                $this->info('Building the evaluation school…');
                $school = $builder->build();
            }

            $results = $runner->run($school, $variants, $caseIds, function (EvalResult $result, float $seconds): void {
                $this->line(sprintf(
                    '%s · %s · %s · %d s%s',
                    $result->caseId, $result->variant, $result->status, (int) round($seconds),
                    $result->error === null ? '' : ' · '.$result->error,
                ));
            });
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $dir = $this->option('out') ?: storage_path('app/ai-eval/'.now()->format('YmdHis'));
        $report->write($dir, AiEvalRunner::catalog(), $results, $variants, (int) $this->option('seed'));

        $this->newLine();
        $this->info("Output: {$dir}");
        $this->warn('clickup.md and key.json show which variant wrote each answer: share them only after the blind review.');
        $this->table(
            ['Variant', 'Calls', 'Errors', 'Skipped', 'Est. cost USD', 'Avg latency s'],
            collect($report->totals($results))->map(fn (array $t, string $label) => [
                $label, $t['calls'], $t['errors'], $t['skipped'],
                $t['cost'] === null ? '—' : number_format($t['cost'], 4),
                $t['latency'] === null ? '—' : round($t['latency'] / 1000, 1),
            ])->values()->all(),
        );

        return self::SUCCESS;
    }
}
