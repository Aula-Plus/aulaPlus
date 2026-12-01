<?php

use App\Models\AIProposal;
use App\Models\AiUsageRecord;
use App\Services\AI\AiInstructions;
use App\Services\AiEval\AiEvalRunner;
use App\Services\AiEval\EvalResult;
use App\Services\AiEval\EvalSchool;
use App\Services\AiEval\EvalSchoolBuilder;
use App\Services\AiEval\EvalVariant;
use App\Support\StudentNameMatcher;
use App\Support\Tenancy;
use Database\Seeders\CurricularFrameworkSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => $this->seed(CurricularFrameworkSeeder::class));

/** @param  array<string, mixed>  $overrides */
function evalClassDraft(array $overrides = []): array
{
    return array_replace_recursive([
        'title' => 'Fracciones en movimiento',
        'duration_minutes' => 40,
        'sections' => [
            'opening' => ['duration_minutes' => 10, 'content' => 'Tiras de papel para doblar.'],
            'central_activity' => ['duration_minutes' => 20, 'content' => 'En parejas comparan fracciones.'],
            'closing' => ['duration_minutes' => 10, 'content' => 'Puesta en común.'],
            'materials' => ['content' => 'Tiras de papel.'],
            'assessment' => ['content' => 'Pregunta de salida.'],
        ],
        'rationale' => 'Propuse material concreto para este grupo.',
        'data_used' => [],
    ], $overrides);
}

function evalAssessmentDraft(): array
{
    return [
        'purpose' => 'Evaluar la comprensión de textos expositivos',
        'duration_minutes' => 60,
        'content' => ['questions' => [['q' => '¿Cuál es la idea principal?']]],
        'suggested_curricular_items' => [],
        'rationale' => 'Una sola prueba accesible para todo el grupo.',
        'data_used' => [],
    ];
}

/** A reply with the draft the request's schema asks for (class or assessment). */
function evalReply(?array $classDraft = null, string $stopReason = 'end_turn'): Closure
{
    return function (Request $request) use ($classDraft, $stopReason) {
        $draft = str_contains((string) $request['system'], '"purpose": string') ? evalAssessmentDraft() : ($classDraft ?? evalClassDraft());

        return Http::response([
            'content' => [['type' => 'text', 'text' => json_encode($draft, JSON_UNESCAPED_UNICODE)]],
            'stop_reason' => $stopReason,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 500],
        ], 200);
    };
}

function evalSchool(): EvalSchool
{
    return app(EvalSchoolBuilder::class)->build();
}

it('runs every case of every variant through the job', function () {
    Http::fake(['api.anthropic.com/*' => evalReply()]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [
        EvalVariant::fromOption('a,model-a,default,current'),
        EvalVariant::fromOption('b,model-b,default,current'),
    ], ['C01', 'C04']);

    expect($results)->toHaveCount(4)
        ->and(collect($results)->pluck('status')->unique()->all())->toBe([EvalResult::COMPLETED])
        ->and(AIProposal::withoutGlobalScopes()->count())->toBe(4);

    foreach ($results as $result) {
        expect($result->inputTokens)->toBe(1000)->and($result->outputTokens)->toBe(500);
    }
});

it('passes every case through the app\'s request validation', function () {
    Http::fake(['api.anthropic.com/*' => evalReply()]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [EvalVariant::fromOption('a,model-a,default,current')]);

    expect($results)->toHaveCount(14);
    foreach ($results as $result) {
        expect($result->status)->toBe(EvalResult::COMPLETED, "{$result->caseId}: {$result->error}");
    }
});

it('uses each variant\'s model, effort and instructions', function () {
    $base = sys_get_temp_dir().'/ai-eval-sets-'.bin2hex(random_bytes(6));
    foreach (['current' => 'A', 'candidate' => 'B'] as $set => $mark) {
        mkdir("{$base}/{$set}", 0777, true);
        file_put_contents("{$base}/{$set}/system.txt", "Sistema {$mark}.\n{{rationale}}{{school_instruction}}\n{{schema}}");
        file_put_contents("{$base}/{$set}/rationale.txt", "Por qué {$mark}.\n{{class_only}}");
        file_put_contents("{$base}/{$set}/rationale_class.txt", "Clase {$mark}.");
    }
    app()->instance(AiInstructions::class, new AiInstructions($base));
    Http::fake(['api.anthropic.com/*' => evalReply()]);

    app(AiEvalRunner::class)->run(evalSchool(), [
        EvalVariant::fromOption('a,model-a,low,current'),
        EvalVariant::fromOption('b,model-b,default,candidate'),
    ], ['C01']);

    Http::assertSent(fn (Request $request) => $request['model'] === 'model-a'
        && $request['output_config']['effort'] === 'low'
        && str_starts_with($request['system'], 'Sistema A.'));
    Http::assertSent(fn (Request $request) => $request['model'] === 'model-b'
        && ! isset($request['output_config'])
        && str_starts_with($request['system'], 'Sistema B.'));

    $versions = AiUsageRecord::withoutGlobalScopes()->pluck('prompt_version')->unique();
    expect($versions)->toHaveCount(2)
        ->and(config('services.anthropic.model'))->toBe('test-model')
        ->and(config('services.ai.effort'))->toBeNull()
        ->and(app(AiInstructions::class)->set())->toBe('current');
});

it('stops a variant after a provider failure on its first case', function (string $failure) {
    $calls = 0;
    match ($failure) {
        'http' => Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response(['error' => 'not found'], 404);
        }),
        'unreachable' => Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('timed out');
        }),
        'not configured' => (function () use (&$calls) {
            config(['services.ai.provider' => 'bedrock', 'services.bedrock.api_key' => 'k', 'services.bedrock.region' => 'eu-west-1']);
            Http::fake(function () use (&$calls) {
                $calls++;

                return Http::response([], 500);
            });
        })(),
    };

    $model = $failure === 'not configured' ? 'us.anthropic.claude-sonnet-5-5' : 'model-x';
    $results = app(AiEvalRunner::class)->run(evalSchool(), [EvalVariant::fromOption("x,{$model},default,current")], ['C01', 'C03', 'C07']);

    expect($results[0]->status)->toBe(EvalResult::ERROR)
        ->and($results[1]->status)->toBe(EvalResult::SKIPPED)
        ->and($results[2]->status)->toBe(EvalResult::SKIPPED)
        ->and($results[1]->error)->toStartWith('la variante falló en el primer caso')
        ->and($calls)->toBe(match ($failure) {
            'http' => 3,
            'unreachable' => 3,
            'not configured' => 0,
        });
})->with(['http', 'unreachable', 'not configured']);

it('keeps going after an invalid answer on the first case', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'no es JSON']], 'stop_reason' => 'end_turn'], 200)]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [EvalVariant::fromOption('x,model-x,default,current')], ['C01', 'C03']);

    expect(collect($results)->pluck('status')->all())->toBe([EvalResult::ERROR, EvalResult::ERROR]);
    Http::assertSentCount(2);
});

it('skips the regeneration case when its base case failed', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'no es JSON']], 'stop_reason' => 'end_turn'], 200)]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [EvalVariant::fromOption('x,model-x,default,current')], ['C01', 'C02', 'C13']);

    expect($results[1]->status)->toBe(EvalResult::ERROR)
        ->and($results[2]->status)->toBe(EvalResult::SKIPPED)
        ->and($results[2]->error)->toBe('falló el caso base C02');
    Http::assertSentCount(2);
});

it('sends the C02 draft as reference for C13', function () {
    Http::fake(['api.anthropic.com/*' => evalReply()]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [EvalVariant::fromOption('x,model-x,default,current')], ['C02', 'C13']);

    expect($results[1]->status)->toBe(EvalResult::COMPLETED);
    $c13 = AIProposal::withoutGlobalScopes()->find($results[1]->proposalId);
    expect($c13->input_parameters['reference_proposal_id'])->toBe($results[0]->proposalId)
        ->and($c13->input_parameters['regenerate_sections'])->toBe(['central_activity']);

    Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], '"reference_example"')
        && str_contains($request['messages'][0]['content'], '"regenerate_sections"'));
});

it('flags echoes, counts, cut replies and student names', function () {
    $school = evalSchool();
    $student = Tenancy::forSchool($school->school, fn () => $school->groups['9cb']->students()->first()->full_name);
    $echoing = evalReply(evalClassDraft([
        'rationale' => "Como una alumna casi no habla, 3 alumnos tienen tiempo extra. Trabaja con {$student}.",
    ]));
    $cutReply = evalReply(stopReason: 'max_tokens');
    $calls = 0;
    Http::fake(['api.anthropic.com/*' => function (Request $request) use (&$calls, $echoing, $cutReply) {
        return ++$calls === 1 ? $echoing($request) : $cutReply($request);
    }]);

    [$result] = app(AiEvalRunner::class)->run($school, [EvalVariant::fromOption('x,model-x,default,current')], ['C08']);

    expect($result->flags)->toContain('eco: casi no habla', 'eco: una alumna', 'posible conteo de alumnos')
        ->and($result->nameLeak)->toBeTrue();

    [$cut] = app(AiEvalRunner::class)->run($school, [EvalVariant::fromOption('x,model-x,default,current')], ['C08']);

    expect($cut->flags)->toContain('respuesta cortada')
        ->and($cut->status)->toBe(EvalResult::ERROR);
});

it('rejects a malformed variant', function (string $option) {
    EvalVariant::fromOption($option);
})->with(['only,two', 'a,model,turbo,current', 'a,,default,current'])->throws(InvalidArgumentException::class);

it('rejects an unknown instruction set before any call', function () {
    Http::fake();

    expect(fn () => app(AiEvalRunner::class)->run(evalSchool(), [
        EvalVariant::fromOption('a,model-a,default,current'),
        EvalVariant::fromOption('b,model-b,default,candidat'),
    ], ['C01']))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('finds names at the start of a line and ignores ordinary words', function () {
    $school = evalSchool();
    [$first] = Tenancy::forSchool($school->school, fn () => explode(' ', $school->groups['7cb']->students()->first()->full_name));
    $calls = 0;
    Http::fake(['api.anthropic.com/*' => function (Request $request) use (&$calls, $first) {
        $calls++;
        $text = $calls === 1
            ? 'Observamos las fases de la luna, como máximo en grupos de cuatro, con el franco del patio.'
            : "Primero en ronda.\n{$first} lee la consigna.";

        return evalReply(evalClassDraft(['sections' => ['central_activity' => ['content' => $text]]]))($request);
    }]);

    [$clean, $named] = app(AiEvalRunner::class)->run($school, [
        EvalVariant::fromOption('a,model-a,default,current'),
        EvalVariant::fromOption('b,model-b,default,current'),
    ], ['C07']);

    expect($clean->nameLeak)->toBeFalse()
        ->and($named->nameLeak)->toBeTrue();
});

it('never flags the cases\' own wording as a student name', function () {
    $school = evalSchool();
    $wording = collect(AiEvalRunner::catalog())
        ->map(fn (array $case) => $case['title'].' '.$case['request'].' '.json_encode($case['parameters'], JSON_UNESCAPED_UNICODE))
        ->implode("\n");

    Tenancy::forSchool($school->school, function () use ($school, $wording) {
        foreach ($school->groups as $key => $group) {
            expect(StudentNameMatcher::forGroup($group)->containsAnyName($wording))->toBeFalse("group {$key}");
        }
    });
});

it('restores model, effort and set when a case throws, and stops that variant', function () {
    $base = sys_get_temp_dir().'/ai-eval-sets-'.bin2hex(random_bytes(6));
    mkdir("{$base}/current", 0777, true);
    mkdir("{$base}/broken", 0777, true);
    foreach (['system' => "S.\n{{rationale}}{{school_instruction}}\n{{schema}}", 'rationale' => "R.\n{{class_only}}", 'rationale_class' => 'C.'] as $name => $text) {
        file_put_contents("{$base}/current/{$name}.txt", $text);
    }
    file_put_contents("{$base}/broken/system.txt", 'Sin el resto de los archivos.');
    app()->instance(AiInstructions::class, new AiInstructions($base));
    Http::fake(['api.anthropic.com/*' => evalReply()]);

    $results = app(AiEvalRunner::class)->run(evalSchool(), [
        EvalVariant::fromOption('x,model-x,high,broken'),
        EvalVariant::fromOption('y,model-y,default,current'),
    ], ['C01', 'C03']);

    expect($results[0]->status)->toBe(EvalResult::ERROR)
        ->and($results[0]->error)->toStartWith('error inesperado:')
        ->and($results[1]->status)->toBe(EvalResult::SKIPPED)
        ->and($results[2]->status)->toBe(EvalResult::COMPLETED)
        ->and($results[3]->status)->toBe(EvalResult::COMPLETED)
        ->and(config('services.anthropic.model'))->toBe('test-model')
        ->and(config('services.ai.effort'))->toBeNull()
        ->and(app(AiInstructions::class)->set())->toBe('current');
    Http::assertSent(fn (Request $request) => $request['model'] === 'model-y' && ! isset($request['output_config']));
    Http::assertNotSent(fn (Request $request) => $request['model'] === 'model-x');
});
