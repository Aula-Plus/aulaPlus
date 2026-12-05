<?php

namespace App\Services\AiEval;

use App\Enums\AIProposalStatus;
use App\Http\Requests\GenerateAIProposalRequest;
use App\Jobs\GenerateAIProposalJob;
use App\Models\AIProposal;
use App\Models\AiUsageRecord;
use App\Models\Group;
use App\Services\AI\AiInstructions;
use App\Support\AiProvider;
use App\Support\StudentNameMatcher;
use App\Support\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Runs the evaluation cases × variants through the app's own path: the same
 * request validation as a teacher's «Generar» (GenerateAIProposalRequest),
 * a pending AIProposal, and GenerateAIProposalJob (context, AiClient, parse,
 * validate, normalize). Nothing is copied from the prompt.
 *
 * Per variant it sets the model, the effort and the instruction set, and
 * restores all three afterwards (also on failure). A variant whose first
 * case fails because of the provider (HTTP error, unreachable, not
 * configured) is not run further: a wrong model id should cost one call,
 * not fourteen, nor hang on fourteen timeouts.
 */
class AiEvalRunner
{
    /** Proposal error messages that mean «the provider failed», not «the answer was bad». */
    private const PROVIDER_ERRORS = [AiProvider::NOT_CONFIGURED, 'Could not reach the AI provider after retries.'];

    private const PROVIDER_HTTP_ERROR_PREFIX = 'AI provider returned HTTP ';

    private const UNEXPECTED_ERROR_PREFIX = 'error inesperado: ';

    public function __construct(protected AiInstructions $instructions) {}

    /** @return list<array<string, mixed>> the case catalog, in order */
    public static function catalog(): array
    {
        return require resource_path('ai-eval/cases.php');
    }

    /**
     * @param  list<EvalVariant>  $variants
     * @param  list<string>  $caseIds  empty = every case
     * @param  (callable(EvalResult, float): void)|null  $progress  called after each case with its seconds
     * @return list<EvalResult>
     */
    public function run(EvalSchool $school, array $variants, array $caseIds = [], ?callable $progress = null): array
    {
        $cases = $this->selectCases($caseIds);
        $this->assertSetsExist($variants);

        $results = [];
        foreach ($variants as $variant) {
            array_push($results, ...$this->runVariant($school, $variant, $cases, $progress));
        }

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @return list<EvalResult>
     */
    protected function runVariant(EvalSchool $school, EvalVariant $variant, array $cases, ?callable $progress): array
    {
        $modelKey = AiProvider::provider() === AiProvider::BEDROCK ? 'services.bedrock.model' : 'services.anthropic.model';
        $original = ['model' => config($modelKey), 'effort' => config('services.ai.effort'), 'set' => $this->instructions->set()];

        try {
            config([$modelKey => $variant->model, 'services.ai.effort' => $variant->effort]);
            $this->instructions->use($variant->instructions);
            $results = [];
            $proposals = [];
            $stopReason = null;
            $firstRun = true;

            foreach ($cases as $case) {
                $started = microtime(true);

                $result = match (true) {
                    $stopReason !== null => new EvalResult($case['id'], $variant->label, EvalResult::SKIPPED, error: $stopReason),
                    $case['regenerates'] !== null && ! isset($proposals[$case['regenerates']]) => new EvalResult(
                        $case['id'], $variant->label, EvalResult::SKIPPED, error: "falló el caso base {$case['regenerates']}",
                    ),
                    default => $this->runSafely($school, $variant, $case, $proposals),
                };

                if ($result->status === EvalResult::COMPLETED) {
                    $proposals[$case['id']] = $result->proposalId;
                }

                // The first case that actually ran decides: a provider (or
                // unexpected) failure there would repeat in every case.
                if ($result->status !== EvalResult::SKIPPED) {
                    if ($firstRun && $result->status === EvalResult::ERROR && $this->isProviderFailure($result->error)) {
                        $stopReason = "la variante falló en el primer caso: {$result->error}";
                    }
                    $firstRun = false;
                }

                $results[] = $result;

                if ($progress !== null) {
                    $progress($result, microtime(true) - $started);
                }
            }

            return $results;
        } finally {
            config([$modelKey => $original['model'], 'services.ai.effort' => $original['effort']]);
            $this->instructions->use($original['set']);
        }
    }

    /**
     * One case; an unexpected exception becomes an error result (the calls
     * already paid for in this run are kept) and stops the variant when it
     * happens on its first case.
     *
     * @param  array<string, mixed>  $case
     * @param  array<string, int>  $proposals
     */
    protected function runSafely(EvalSchool $school, EvalVariant $variant, array $case, array $proposals): EvalResult
    {
        try {
            return $this->runCase($school, $variant, $case, $proposals);
        } catch (\Throwable $e) {
            return new EvalResult($case['id'], $variant->label, EvalResult::ERROR, error: self::UNEXPECTED_ERROR_PREFIX.class_basename($e));
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, int>  $proposals  case id => completed proposal id (this variant)
     */
    protected function runCase(EvalSchool $school, EvalVariant $variant, array $case, array $proposals): EvalResult
    {
        $group = $school->groups[$case['group']];

        $proposal = Tenancy::forSchool($school->school, function () use ($school, $case, $group, $proposals): AIProposal|string {
            try {
                $parameters = $this->validatedParameters($school, $case, $group, $proposals);
            } catch (ValidationException $e) {
                return 'parámetros inválidos: '.implode(' ', array_keys($e->errors()));
            } catch (AuthorizationException) {
                return 'el docente de prueba no puede pedir este caso';
            }

            return AIProposal::query()->create([
                'group_id' => $group->id,
                'requested_by_id' => $school->teacher->id,
                'type' => $case['type'],
                'input_parameters' => $parameters,
                'status' => AIProposalStatus::Pending,
            ]);
        });

        if (is_string($proposal)) {
            return new EvalResult($case['id'], $variant->label, EvalResult::ERROR, error: $proposal);
        }

        GenerateAIProposalJob::dispatchSync($proposal);

        return Tenancy::forSchool($school->school, fn () => $this->resultFor($case, $variant, $group, $proposal->refresh()));
    }

    /**
     * The parameters exactly as the app would keep them: the case's
     * parameters with ids resolved, run through GenerateAIProposalRequest
     * (authorization, rules, and its parameters() filter).
     *
     * @param  array<string, mixed>  $case
     * @param  array<string, int>  $proposals
     * @return array<string, mixed>
     */
    protected function validatedParameters(EvalSchool $school, array $case, Group $group, array $proposals): array
    {
        $parameters = $case['parameters'];

        if ($case['unit'] !== null) {
            $unit = $school->units[$case['unit']];
            $parameters['unit_id'] = $unit->id;
            if (($parameters['unit_objective_ids'] ?? null) === 'all') {
                $parameters['unit_objective_ids'] = $unit->objectives()->orderBy('position')->pluck('id')->all();
            }
        } elseif ($case['subject'] !== null) {
            $parameters['subject_id'] = $school->subjects[$case['subject']]->id;
        }

        if ($case['regenerates'] !== null) {
            $parameters['reference_proposal_id'] = $proposals[$case['regenerates']];
        }

        $request = GenerateAIProposalRequest::create(
            "/api/v1/groups/{$group->id}/assistant/generate",
            'POST',
            ['type' => $case['type'], 'parameters' => $parameters],
        );
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(fn () => $school->teacher);
        $route = (new Route('POST', 'api/v1/groups/{group}/assistant/generate', []))->bind($request);
        $route->setParameter('group', $group);
        $request->setRouteResolver(fn () => $route);

        $request->validateResolved();

        return $request->parameters();
    }

    /** @param  array<string, mixed>  $case */
    protected function resultFor(array $case, EvalVariant $variant, Group $group, AIProposal $proposal): EvalResult
    {
        $usage = AiUsageRecord::query()
            ->where('subject_type', $proposal->getMorphClass())
            ->where('subject_id', $proposal->id)
            ->latest('id')
            ->first();

        $completed = $proposal->status === AIProposalStatus::Completed;
        $draft = $completed ? $proposal->raw_response : null;

        return new EvalResult(
            caseId: $case['id'],
            variant: $variant->label,
            status: $completed ? EvalResult::COMPLETED : EvalResult::ERROR,
            proposalId: $proposal->id,
            error: $completed ? null : $proposal->error_message,
            draft: $draft,
            stopReason: $usage?->stop_reason,
            inputTokens: (int) $usage?->input_tokens,
            outputTokens: (int) $usage?->output_tokens,
            costUsd: $usage?->estimated_cost_usd === null ? null : (float) $usage->estimated_cost_usd,
            latencyMs: $usage?->latency_ms,
            nameLeak: $draft !== null && StudentNameMatcher::forGroup($group)->containsAnyName($this->draftText($draft)),
            flags: $this->flags($case, $draft, $usage?->stop_reason),
            promptVersion: $usage?->prompt_version,
        );
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>|null  $draft
     * @return list<string>
     */
    protected function flags(array $case, ?array $draft, ?string $stopReason): array
    {
        $flags = [];

        if ($draft !== null) {
            $text = $this->draftText($draft);
            foreach ($case['must_not_contain'] as $echo) {
                if (mb_stripos($text, $echo) !== false) {
                    $flags[] = "eco: {$echo}";
                }
            }

            if (preg_match('/\b\d+\s+alumn/iu', (string) ($draft['rationale'] ?? '')) === 1) {
                $flags[] = 'posible conteo de alumnos';
            }
        }

        if ($stopReason === 'max_tokens') {
            $flags[] = 'respuesta cortada';
        }

        return $flags;
    }

    /**
     * Every string of the draft, one per line: what name and echo checks
     * read. Not JSON — escaping would glue "\n" to the next word.
     *
     * @param  array<string, mixed>  $draft
     */
    protected function draftText(array $draft): string
    {
        $strings = [];
        array_walk_recursive($draft, function (mixed $value) use (&$strings): void {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        return implode("\n", $strings);
    }

    protected function isProviderFailure(?string $error): bool
    {
        return $error !== null
            && (in_array($error, self::PROVIDER_ERRORS, true)
                || Str::startsWith($error, [self::PROVIDER_HTTP_ERROR_PREFIX, self::UNEXPECTED_ERROR_PREFIX]));
    }

    /**
     * @param  list<string>  $caseIds
     * @return list<array<string, mixed>>
     */
    protected function selectCases(array $caseIds): array
    {
        $catalog = self::catalog();

        if ($caseIds === []) {
            return $catalog;
        }

        $unknown = array_diff($caseIds, array_column($catalog, 'id'));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown case(s): '.implode(', ', $unknown).'.');
        }

        return array_values(array_filter($catalog, fn (array $case) => in_array($case['id'], $caseIds, true)));
    }

    /**
     * Every variant's instruction set must exist before the first call.
     *
     * @param  list<EvalVariant>  $variants
     */
    public function assertSetsExist(array $variants): void
    {
        $current = $this->instructions->set();

        try {
            foreach ($variants as $variant) {
                $this->instructions->use($variant->instructions);
            }
        } finally {
            $this->instructions->use($current);
        }
    }
}
