<?php

use App\Models\School;
use App\Services\AiEval\EvalSchoolBuilder;
use Database\Seeders\CurricularFrameworkSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(CurricularFrameworkSeeder::class);
    $this->evalOut = sys_get_temp_dir().'/ai-eval-out-'.bin2hex(random_bytes(6));
});

/** Valid class or assessment draft, by the schema the request asks for. */
function fakeEvalProvider(): void
{
    Http::fake(['api.anthropic.com/*' => function (Request $request) {
        $draft = str_contains((string) $request['system'], '"purpose": string')
            ? ['purpose' => 'Prueba de textos expositivos', 'duration_minutes' => 60, 'content' => ['questions' => [['q' => '¿Idea principal?']]], 'suggested_curricular_items' => [], 'rationale' => 'Una sola prueba.', 'data_used' => []]
            : [
                'title' => 'TÍTULO-DEL-BORRADOR',
                'duration_minutes' => 40,
                'sections' => [
                    'opening' => ['duration_minutes' => 10, 'content' => 'Apertura.'],
                    'central_activity' => ['duration_minutes' => 20, 'content' => 'Actividad.'],
                    'closing' => ['duration_minutes' => 10, 'content' => 'Cierre.'],
                    'materials' => ['content' => 'Tiras.'],
                    'assessment' => ['content' => 'Pregunta.'],
                ],
                'rationale' => 'Porque sí.',
                'data_used' => [],
            ];

        return Http::response([
            'content' => [['type' => 'text', 'text' => json_encode($draft, JSON_UNESCAPED_UNICODE)]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ], 200);
    }]);
}

it('always refuses production', function () {
    app()->detectEnvironment(fn () => 'production');
    Http::fake();

    $this->artisan('app:ai-eval', ['--variant' => ['a,model-a,default,current']])
        ->expectsOutputToContain('production')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

it('has no flag to run in production', function () {
    expect(Artisan::all()['app:ai-eval']->getDefinition()->hasOption('allow-production'))->toBeFalse();
});

it('refuses when no variant is given', function () {
    $this->artisan('app:ai-eval')->assertExitCode(1);
});

it('refuses when the provider is not configured', function () {
    config(['services.ai.provider' => 'bedrok']);
    Http::fake();

    $this->artisan('app:ai-eval', ['--variant' => ['a,model-a,default,current']])
        ->expectsOutputToContain('AI provider is not configured.')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

it('refuses an unknown instruction set before any call or rebuild', function () {
    Http::fake();

    $this->artisan('app:ai-eval', ['--variant' => ['a,model-a,default,candidat'], '--cases' => 'C01', '--out' => $this->evalOut, '--fresh' => true])
        ->expectsOutputToContain('Unknown instruction set')
        ->assertExitCode(1);

    Http::assertNothingSent();
    expect(School::query()->where('slug', EvalSchoolBuilder::SLUG)->exists())->toBeFalse();
});

it('writes the five files', function () {
    fakeEvalProvider();

    $this->artisan('app:ai-eval', [
        '--variant' => ['a,model-a,default,current', 'b,model-b,low,current'],
        '--cases' => 'C01,C02,C13',
        '--out' => $this->evalOut,
    ])->expectsOutputToContain('C13 · b · completed')->assertExitCode(0);

    foreach (['blind.html', 'key.json', 'metrics.csv', 'results.json', 'clickup.md'] as $file) {
        expect(file_exists("{$this->evalOut}/{$file}"))->toBeTrue();
    }

    $rows = array_filter(explode("\n", trim(file_get_contents("{$this->evalOut}/metrics.csv"))));
    $key = json_decode(file_get_contents("{$this->evalOut}/key.json"), true);

    expect($rows)->toHaveCount(7)
        ->and(array_keys($key))->toBe(['C01', 'C02', 'C13']);
    foreach ($key as $letters) {
        expect(collect($letters)->sort()->values()->all())->toBe(['a', 'b']);
    }
});

it('writes a blind file without variant hints', function () {
    fakeEvalProvider();
    $run = function (string $out, int $seed) {
        $this->artisan('app:ai-eval', [
            '--variant' => ['sonnet-x,model-sonnet,low,current', 'haiku-y,model-haiku,default,current'],
            '--cases' => 'C01,C03,C07,C08,C14',
            '--seed' => $seed,
            '--out' => $out,
        ])->assertExitCode(0);

        return json_decode(file_get_contents("{$out}/key.json"), true);
    };

    $first = $run($this->evalOut, 7);
    $blind = mb_strtolower(file_get_contents("{$this->evalOut}/blind.html"));
    foreach (['sonnet', 'haiku', 'model-', 'tokens', 'usd', 'low', 'current', 'latenc'] as $hint) {
        expect($blind)->not->toContain($hint);
    }

    expect($run($this->evalOut.'-same', 7))->toBe($first)
        ->and($run($this->evalOut.'-other', 8))->not->toBe($first);
});

it('never prints drafts or prompts', function () {
    fakeEvalProvider();

    $this->artisan('app:ai-eval', ['--variant' => ['a,model-a,default,current'], '--cases' => 'C01', '--out' => $this->evalOut])
        ->doesntExpectOutputToContain('TÍTULO-DEL-BORRADOR')
        ->doesntExpectOutputToContain('CONTEXTO:')
        ->doesntExpectOutputToContain('test-key')
        ->assertExitCode(0);
});
