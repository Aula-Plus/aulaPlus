<?php

namespace App\Services\AiEval;

use App\Services\AI\AiClient;
use InvalidArgumentException;

/**
 * One configuration the evaluation runs every case with: a model id, an
 * optional reasoning effort and an instruction set. Built from the command
 * option `label,model,effort,instructions` (`effort` = `default` → none sent).
 */
final readonly class EvalVariant
{
    public function __construct(
        public string $label,
        public string $model,
        public ?string $effort,
        public string $instructions,
    ) {}

    public static function fromOption(string $option): self
    {
        $parts = array_map('trim', explode(',', $option));

        if (count($parts) !== 4 || in_array('', $parts, true)) {
            throw new InvalidArgumentException("A variant is label,model,effort,instructions; got [{$option}].");
        }

        [$label, $model, $effort, $instructions] = $parts;

        if ($effort !== 'default' && ! in_array($effort, AiClient::EFFORTS, true)) {
            throw new InvalidArgumentException("Unknown effort [{$effort}]: use default or one of ".implode(', ', AiClient::EFFORTS).'.');
        }

        return new self($label, $model, $effort === 'default' ? null : $effort, $instructions);
    }
}
