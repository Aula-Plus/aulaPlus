<?php

namespace App\Services\AiEval;

use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Writes the evaluation output folder:
 *
 * - blind.html — for the reviewers (Eitán, Galia): each case's request and
 *   its completed answers as «Respuesta A/B/…», shuffled per case with the
 *   seed. Nothing about the variant: no model, effort, set, tokens, cost,
 *   latency, flags or ids.
 * - key.json — case → letter → variant label (kept by Tiago, not shared).
 * - metrics.csv — one row per case and variant.
 * - results.json — every result, drafts included.
 * - clickup.md — per-case summary for the ClickUp comment (es).
 *
 * The folder holds drafts of fictitious cases only; nothing here is logged.
 */
class AiEvalReport
{
    private const SECTION_LABELS = [
        'opening' => 'Apertura',
        'central_activity' => 'Actividad central',
        'closing' => 'Cierre',
        'materials' => 'Materiales',
        'assessment' => 'Cómo se evalúa',
    ];

    /**
     * @param  list<array<string, mixed>>  $cases  the catalog (AiEvalRunner::catalog())
     * @param  list<EvalResult>  $results
     * @param  list<EvalVariant>  $variants
     */
    public function write(string $dir, array $cases, array $results, array $variants, int $seed): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Could not create [{$dir}].");
        }

        $ran = array_values(array_filter($cases, fn (array $case) => $this->resultsOf($results, $case['id']) !== []));
        $letters = $this->letters($ran, $results, $seed);

        file_put_contents("{$dir}/blind.html", $this->blind($ran, $results, $letters));
        file_put_contents("{$dir}/key.json", json_encode($this->key($letters), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        file_put_contents("{$dir}/results.json", json_encode(array_map(fn (EvalResult $r) => $r->toArray(), $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        file_put_contents("{$dir}/clickup.md", $this->clickup($ran, $results, $variants));
        $this->metrics("{$dir}/metrics.csv", $results);
    }

    /**
     * Per-variant totals: calls actually sent, errors, cost, average latency.
     *
     * @param  list<EvalResult>  $results
     * @return array<string, array{calls: int, errors: int, skipped: int, cost: float|null, latency: int|null}>
     */
    public function totals(array $results): array
    {
        $totals = [];
        foreach ($results as $result) {
            $totals[$result->variant] ??= ['calls' => 0, 'errors' => 0, 'skipped' => 0, 'cost' => null, 'latencies' => []];
            $row = &$totals[$result->variant];

            if ($result->latencyMs !== null) {
                $row['calls']++;
                $row['latencies'][] = $result->latencyMs;
            }
            $row['errors'] += $result->status === EvalResult::ERROR ? 1 : 0;
            $row['skipped'] += $result->status === EvalResult::SKIPPED ? 1 : 0;
            if ($result->costUsd !== null) {
                $row['cost'] = ($row['cost'] ?? 0.0) + $result->costUsd;
            }
            unset($row);
        }

        return array_map(fn (array $row) => [
            'calls' => $row['calls'],
            'errors' => $row['errors'],
            'skipped' => $row['skipped'],
            'cost' => $row['cost'],
            'latency' => $row['latencies'] === [] ? null : (int) round(array_sum($row['latencies']) / count($row['latencies'])),
        ], $totals);
    }

    /**
     * case id => letter => result, completed answers only, shuffled per case
     * with a seeded generator (same seed, same letters; no global state).
     *
     * @param  list<array<string, mixed>>  $cases
     * @param  list<EvalResult>  $results
     * @return array<string, array<string, EvalResult>>
     */
    protected function letters(array $cases, array $results, int $seed): array
    {
        $letters = [];
        foreach ($cases as $index => $case) {
            $answers = array_values(array_filter(
                $this->resultsOf($results, $case['id']),
                fn (EvalResult $r) => $r->status === EvalResult::COMPLETED,
            ));
            $answers = (new Randomizer(new Mt19937($seed + $index)))->shuffleArray($answers);

            $letters[$case['id']] = [];
            foreach ($answers as $i => $answer) {
                $letters[$case['id']][chr(ord('A') + $i)] = $answer;
            }
        }

        return $letters;
    }

    /**
     * @param  array<string, array<string, EvalResult>>  $letters
     * @return array<string, array<string, string>>
     */
    protected function key(array $letters): array
    {
        return array_map(fn (array $answers) => array_map(fn (EvalResult $r) => $r->variant, $answers), $letters);
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  list<EvalResult>  $results
     * @param  array<string, array<string, EvalResult>>  $letters
     */
    protected function blind(array $cases, array $results, array $letters): string
    {
        $body = '';
        foreach ($cases as $case) {
            $body .= '<section class="case"><h2>'.e($case['title']).'</h2>';
            $body .= '<p class="request"><b>Pedido del docente:</b> '.e($case['request']).'</p>';
            if ($case['note'] !== null) {
                $body .= '<p class="note">'.e($case['note']).'</p>';
            }

            if ($letters[$case['id']] === []) {
                $body .= '<p class="none">Ninguna respuesta para este caso.</p>';
            }

            foreach ($letters[$case['id']] as $letter => $result) {
                $body .= '<article class="answer"><h3>Respuesta '.$letter.'</h3>'.$this->draftHtml((array) $result->draft).'</article>';
            }

            $body .= '<p class="vote">Mejor respuesta: ____ · Por qué (una línea): ______________________________</p></section>';
        }

        return <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Aula+ · Prueba de la IA con 14 casos (a ciegas)</title>
        <style>
        body{font:16px/1.55 system-ui,sans-serif;max-width:880px;margin:0 auto;padding:24px;color:#10201c}
        h1{font-size:26px;margin:0 0 8px}h2{font-size:21px;margin:0 0 8px}h3{font-size:17px;margin:16px 0 6px;color:#00463c}
        .intro{background:#e6f5c8;border-radius:10px;padding:12px 16px}
        .case{border-top:2px solid #00463c;margin-top:32px;padding-top:16px}
        .request{margin:6px 0}.note{color:#8a2414;font-size:14px;margin:4px 0}
        .answer{background:#f5f8f6;border:1px solid #dfe7e3;border-radius:10px;padding:4px 16px 12px;margin:14px 0}
        .answer h4{font-size:15px;margin:12px 0 4px}.answer p{margin:4px 0;white-space:pre-wrap}
        .vote{font-size:14px;color:#4b5e58;margin-top:12px}
        dl{margin:4px 0}dt{font-weight:600}dd{margin:0 0 6px 16px}
        </style>
        </head>
        <body>
        <h1>Prueba de la IA con 14 casos</h1>
        <p class="intro">Elegí la mejor respuesta de cada caso y anotá por qué en una línea. Las letras cambian de caso a caso. Todos los datos son ficticios.</p>
        {$body}
        </body>
        </html>

        HTML;
    }

    /** @param  array<string, mixed>  $draft */
    protected function draftHtml(array $draft): string
    {
        $html = '';

        if (isset($draft['sections']) && is_array($draft['sections'])) {
            $html .= '<h4>'.e((string) ($draft['title'] ?? '')).' · '.e((string) ($draft['duration_minutes'] ?? '')).' min</h4>';
            foreach (self::SECTION_LABELS as $key => $label) {
                $section = $draft['sections'][$key] ?? null;
                if (! is_array($section)) {
                    continue;
                }
                $minutes = isset($section['duration_minutes']) ? ' ('.e((string) $section['duration_minutes']).' min)' : '';
                $html .= '<h4>'.$label.$minutes.'</h4><p>'.e((string) ($section['content'] ?? '')).'</p>';
            }
        } else {
            $html .= '<h4>'.e((string) ($draft['purpose'] ?? $draft['name'] ?? $draft['description'] ?? 'Propuesta')).'</h4>';
            if (isset($draft['duration_minutes'])) {
                $html .= '<p>Duración: '.e((string) $draft['duration_minutes']).' min</p>';
            }
            if (isset($draft['content'])) {
                $html .= '<h4>Contenido</h4>'.$this->valueHtml($draft['content']);
            }
        }

        $html .= '<h4>¿Por qué?</h4><p>'.e((string) ($draft['rationale'] ?? '—')).'</p>';

        $dataUsed = is_array($draft['data_used'] ?? null) ? $draft['data_used'] : [];
        $html .= '<h4>Datos usados</h4>';
        if ($dataUsed === []) {
            $html .= '<p>—</p>';
        } else {
            $html .= '<ul>';
            foreach ($dataUsed as $row) {
                $row = (array) $row;
                $html .= '<li>'.e((string) ($row['data'] ?? '')).' — '.e((string) ($row['source'] ?? '')).'. '.e((string) ($row['reason'] ?? '')).'</li>';
            }
            $html .= '</ul>';
        }

        return $html;
    }

    /** An assessment's free-form content as nested, readable lists. */
    protected function valueHtml(mixed $value): string
    {
        if (! is_array($value)) {
            return '<p>'.e(is_bool($value) ? ($value ? 'sí' : 'no') : (string) $value).'</p>';
        }

        $html = '<dl>';
        foreach ($value as $key => $item) {
            $label = is_int($key) ? (string) ($key + 1) : Str::headline((string) $key);
            $html .= '<dt>'.e($label).'</dt><dd>'.$this->valueHtml($item).'</dd>';
        }

        return $html.'</dl>';
    }

    /** @param  list<EvalResult>  $results */
    protected function metrics(string $path, array $results): void
    {
        $file = fopen($path, 'w');
        fputcsv($file, ['case', 'variant', 'status', 'stop_reason', 'input_tokens', 'output_tokens', 'cost_usd', 'latency_ms', 'name_leak', 'flags', 'error'], escape: '');
        foreach ($results as $r) {
            fputcsv($file, [
                $r->caseId, $r->variant, $r->status, $r->stopReason, $r->inputTokens, $r->outputTokens,
                $r->costUsd === null ? '' : number_format($r->costUsd, 6, '.', ''), $r->latencyMs,
                $r->nameLeak ? 'yes' : 'no', implode('; ', $r->flags), $r->error,
            ], escape: '');
        }
        fclose($file);
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  list<EvalResult>  $results
     * @param  list<EvalVariant>  $variants
     */
    protected function clickup(array $cases, array $results, array $variants): string
    {
        $totals = $this->totals($results);
        $md = 'Los 14 casos con la IA real, datos ficticios ('.now()->format('d/m/Y H:i').")\n\n**Variantes**\n";

        foreach ($variants as $variant) {
            $version = collect($results)->first(fn (EvalResult $r) => $r->variant === $variant->label && $r->promptVersion !== null)?->promptVersion;
            $t = $totals[$variant->label] ?? ['calls' => 0, 'errors' => 0, 'skipped' => 0, 'cost' => null, 'latency' => null];
            $md .= sprintf(
                "- %s: modelo %s, esfuerzo %s, instrucciones %s (versión %s). Llamadas %d, errores %d, salteados %d, costo %s, demora promedio %s.\n",
                $variant->label, $variant->model, $variant->effort ?? 'por defecto', $variant->instructions, $version ?? '—',
                $t['calls'], $t['errors'], $t['skipped'], $this->usd($t['cost']), $t['latency'] === null ? '—' : round($t['latency'] / 1000).' s',
            );
        }

        foreach ($cases as $case) {
            $md .= "\n**{$case['id']} · {$case['title']}**\n";
            $md .= 'Pedido: '.$case['request']."\n";
            if ($case['note'] !== null) {
                $md .= 'Nota: '.$case['note']."\n";
            }

            foreach ($this->resultsOf($results, $case['id']) as $r) {
                $md .= sprintf(
                    '- %s: %s, costo %s, demora %s%s%s',
                    $r->variant,
                    $r->status === EvalResult::COMPLETED ? 'completa' : ($r->status === EvalResult::SKIPPED ? 'salteado' : 'error'),
                    $this->usd($r->costUsd),
                    $r->latencyMs === null ? '—' : round($r->latencyMs / 1000).' s',
                    $r->flags === [] && ! $r->nameLeak ? '' : ' · ⚠ '.implode(', ', array_merge($r->flags, $r->nameLeak ? ['nombre de alumno'] : [])),
                    $r->error === null ? '' : ' · '.$r->error,
                )."\n";

                $rationale = trim((string) ($r->draft['rationale'] ?? ''));
                if ($rationale !== '') {
                    $md .= '  ¿Por qué?: '.Str::limit($rationale, 600)."\n";
                }
            }
        }

        return $md;
    }

    private function usd(?float $value): string
    {
        return $value === null ? '—' : 'US$ '.number_format($value, 4, ',', '.');
    }

    /**
     * @param  list<EvalResult>  $results
     * @return list<EvalResult>
     */
    private function resultsOf(array $results, string $caseId): array
    {
        return array_values(array_filter($results, fn (EvalResult $r) => $r->caseId === $caseId));
    }
}
