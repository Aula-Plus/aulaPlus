<?php

use App\Enums\AIProposalType;
use App\Jobs\GenerateAIProposalJob;
use App\Models\AIProposal;
use App\Services\AI\AiInstructions;

/** Exposes the job's protected systemPrompt() for the golden tests. */
function composedPrompt(AIProposalType $type): string
{
    $job = new class(new AIProposal) extends GenerateAIProposalJob
    {
        public function prompt(AIProposalType $type): string
        {
            return $this->systemPrompt($type);
        }
    };

    return $job->prompt($type);
}

/**
 * A throwaway base path with the given sets: ['set' => ['file' => 'text']].
 *
 * @param  array<string, array<string, string>>  $sets
 */
function instructionSets(array $sets): string
{
    $base = sys_get_temp_dir().'/ai-instructions-'.bin2hex(random_bytes(6));

    foreach ($sets as $set => $files) {
        mkdir("{$base}/{$set}", 0777, true);
        foreach ($files as $name => $text) {
            file_put_contents("{$base}/{$set}/{$name}.txt", $text);
        }
    }

    return $base;
}

it('composes today\'s system prompt byte for byte', function (string $type) {
    expect(composedPrompt(AIProposalType::from($type)))
        ->toBe(file_get_contents(base_path("tests/Fixtures/ai-prompts/{$type}.txt")));
})->with(['annual_plan', 'unit', 'class_session', 'assessment']);

it('the job always composes the current set', function () {
    config(['services.ai.instruction_set' => 'candidate']);

    expect(app(AiInstructions::class)->set())->toBe(AiInstructions::SET_CURRENT)
        ->and(composedPrompt(AIProposalType::ClassSession))
        ->toBe(file_get_contents(base_path('tests/Fixtures/ai-prompts/class_session.txt')));
});

it('is one shared instance', function () {
    expect(app(AiInstructions::class))->toBe(app(AiInstructions::class));
});

it('rejects an unknown set', function (string $set) {
    (new AiInstructions)->use($set);
})->with(['candidat', '../current', ''])->throws(InvalidArgumentException::class);

it('fails on an unfilled placeholder', function () {
    $instructions = new AiInstructions(instructionSets(['current' => ['x' => "Hola {{missing}}\n"]]));

    $instructions->text('x');
})->throws(InvalidArgumentException::class, 'missing');

it('fails on a missing file', function () {
    (new AiInstructions(instructionSets(['current' => []])))->text('system');
})->throws(InvalidArgumentException::class);

it('fills placeholders once, ignoring blank lines around the file', function () {
    $instructions = new AiInstructions(instructionSets(['current' => ['x' => "\n\nA {{a}} B {{b}}\n\n"]]));

    expect($instructions->text('x', ['a' => '{{b}}', 'b' => '2']))->toBe('A {{b}} B 2');
});

it('changes the version when a file changes', function () {
    $base = instructionSets([
        'one' => ['system' => 'Texto.', 'rationale' => 'Por qué.'],
        'same' => ['system' => 'Texto.', 'rationale' => 'Por qué.'],
        'other' => ['system' => 'Texto!', 'rationale' => 'Por qué.'],
    ]);
    $version = function (string $set) use ($base): string {
        $instructions = new AiInstructions($base);
        $instructions->use($set);

        return $instructions->version();
    };

    expect($version('one'))->toHaveLength(12)
        ->and($version('one'))->toBe($version('same'))
        ->and($version('one'))->not->toBe($version('other'));
});

it('candidate composes a prompt for every type', function (string $type) {
    app(AiInstructions::class)->use(AiInstructions::SET_CANDIDATE);

    $prompt = composedPrompt(AIProposalType::from($type));
    $current = file_get_contents(base_path("tests/Fixtures/ai-prompts/{$type}.txt"));
    $schemaLine = trim(substr($current, strrpos($current, "\n\n")));

    expect($prompt)->toContain('Respondé ÚNICAMENTE con un objeto JSON válido')
        ->and($prompt)->toEndWith($schemaLine)
        ->and($prompt)->not->toBe($current)
        ->and($prompt)->not->toMatch('/\{\{\w+\}\}/');
})->with(['annual_plan', 'unit', 'class_session', 'assessment']);

it('candidate keeps the output contract', function () {
    app(AiInstructions::class)->use(AiInstructions::SET_CANDIDATE);

    $prompt = composedPrompt(AIProposalType::ClassSession);

    foreach (['"opening"', '"central_activity"', '"closing"', '"materials"', '"assessment"', '"rationale"', '"data_used"', '"regenerate_sections"', '"reference_example"', '"accommodation_input"', '"subject_program"'] as $key) {
        expect($prompt)->toContain($key);
    }
});

it('candidate drops the fixed language and the framework rules', function (string $type) {
    app(AiInstructions::class)->use(AiInstructions::SET_CANDIDATE);

    expect(composedPrompt(AIProposalType::from($type)))
        ->not->toContain('en español, sin HTML')
        ->not->toContain('command words')
        ->not->toContain('MYP')
        ->not->toContain('IGCSE');
})->with(['class_session', 'assessment']);

it('candidate has a different version than current', function () {
    $instructions = app(AiInstructions::class);
    $current = $instructions->version();
    $instructions->use(AiInstructions::SET_CANDIDATE);

    expect($instructions->version())->not->toBe($current);
});
