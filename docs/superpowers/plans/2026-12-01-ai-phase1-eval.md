# AI Instructions as Versioned Sets + 14-Case Model Evaluation — Implementation Plan (Fase 1)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Resumen (es):** Fase 1 del plan de IA de Aula+ (Tiago, 30/11/2026). Deja lista la prueba de modelos con los 14 casos de Eitán sin tocar lo que hoy reciben los docentes. (1) Las instrucciones fijas de las propuestas pasan del código a archivos de texto versionados («juegos de instrucciones»): el juego `current` reproduce byte a byte el texto de hoy, y el juego `candidate` es el borrador v2 que Eitán aprueba el viernes 4/12. La app usa siempre `current`. (2) Cada llamada registra qué versión de instrucciones usó, para saber cuánto consume cada prompt. (3) Se puede fijar el esfuerzo de razonamiento por configuración. (4) Un colegio ficticio de evaluación y el comando `app:ai-eval` corren los 14 casos por el mismo camino que un docente, con Haiku y Sonnet, y dejan un archivo a ciegas para Eitán y Galia, las métricas y el texto para ClickUp. Sin dependencias nuevas, sin promptfoo (decisión de Tiago del 30/11: probar el camino real de la app). Nada del texto `candidate` entra al producto antes de la aprobación de Eitán.

**Goal:** Run the 14 simulation cases through Aula+'s real proposal pipeline with several model/effort/instruction variants, and produce a blind review file, metrics and a per-case ClickUp summary, without changing what teachers get today.

**Architecture:** A new `App\Services\AI\AiInstructions` loads the fixed proposal instructions from `api/resources/ai/instructions/{set}/` and fills a few placeholders. `GenerateAIProposalJob::systemPrompt()` composes from it, always with the set `current` in the app; only the eval command switches sets. `AiCall` carries the set's version hash and `AiClient` stores it in `ai_usage_records.prompt_version`. `AiClient` adds `output_config.effort` when `services.ai.effort` is set. `EvalSchoolBuilder` builds a fictitious school with the groups the cases need; `AiEvalRunner` runs cases × variants with `GenerateAIProposalJob::dispatchSync()`; `AiEvalReport` writes the outputs; `app:ai-eval` wires them with production guards.

**Tech Stack:** Laravel 13, PHP 8.3, Pest, PostgreSQL (tests on SQLite in memory), Sail. No new Composer or npm dependency.

**Spec:** This plan's "Context" section, which condenses: `IA-en-Aulaplus-plan-de-implementacion.pdf` (Tiago, 29/11, Fase 1), ClickUp task 1dfd3mc6exg (description with the 14 cases, Eitán's comments of 28/11 and 29/11, borrador v1 of the instructions posted by the routine on 29/11, `aulaplus-resumen v2`), and Tiago's decisions of 30/11 in chat. Executors read the whole plan, including Context.

## Context (decisions already taken — do not reopen)

- **Nothing of the new instructions reaches teachers before Eitán approves the text (target: Friday 4/12).** «El código se toca solo con lo aprobado» (Eitán, 29/11). This plan only adds the *candidate* text as an inert set used by the eval command. Switching the app to the approved text is a later, separate PR.
- **The 14 cases run only with fictitious data** (Eitán, 29/11). Never against a real school, never with real student names.
- **No promptfoo for now** (Tiago, 30/11): the eval must go through the app's own path (BuildProposalContext → AiClient → parse/validate/normalize), not a copied prompt. Revisit only if instructions start changing often, or for the red-team routine.
- **No output-token cap** (Tiago, 30/11): already done in Fase 0 (`services.ai.max_output_tokens`, model ceiling). Measure consumption per prompt instead.
- **Thinking:** Sonnet 5.5 and Haiku 5.5 think by default when `thinking` is omitted. Effort is set at the top-level `output_config.effort` (`low|medium|high|xhigh|max`), never inside `thinking`. Fase 1 only adds an optional knob to measure it; the default stays "send nothing".
- **Instruction draft v2 content** = borrador v1 (ClickUp comment of 29/11 by the routine, «0. Criterios comunes / 1. Nueva clase / 2. Nueva evaluación / 3. Programa anual y Unidad / 4. Leer un informe») changed by Eitán's three answers of 29/11:
  1. Language: «escribí en el idioma en que se dicta la materia; si no viene, en español» (the subject's language will come from a per-subject field in Fase 2; until then the context has none, so Spanish).
  2. Framework rules (MYP / IGCSE / ANEP command words, competencias) are **removed** from the draft. Do not write them.
  3. Therapeutic companion: the AI only gets whether there is a companion in the classroom for that class (there can be more than one), never whom they accompany; use it to organise the class (pairs, times, space) and never mention it in the proposal or in «¿por qué?». The AI never receives how many students have an accommodation (P16-DEC-13).
  Rules stay written as classroom criteria, not absolute bans («Son criterios de aula, no prohibiciones»). «Leer un informe» stays unchanged.
- **Payload changes are Fase 2, not here** (they change what is sent, need code + approval): subject language field, companion presence instead of a count (`student_cohort_summary.with_therapeutic_companion`), all unit objectives when none is ticked (C01), no ANEP curricular cut for a school's own subject (C07), group performance filtered by subject.
- Cases marked «(después)» in the task (series of classes, «proyecto» type, own material upload, «simulacro» moment, two-subject requests, last year's planner) are **not built**. Their cases still run, mapped to the closest request the app supports, with a note saying how they deviate.
- Reviewers of the blind file: Eitán and Galia. They must not see which model wrote each answer.

## Global Constraints

- **Precondition:** PR #233 (Fase 0: `AiClient`, `ai_usage_records`, `stop_reason`) is merged into `develop` (it was squash-merged with a Spanish title, so check the code, not the log): if `git grep -q "class AiClient" origin/develop -- api/app` fails, stop and tell Tiago. PR #242 is already merged.
- Work on branch `claude/ai-phase1-eval` from `develop`; first commit: this plan at `docs/superpowers/plans/2026-12-01-ai-phase1-eval.md`. Open the PR to `develop` **as draft**.
- Do not modify `api/phpunit.xml`, `api/composer.json`, `api/composer.lock`, any `CLAUDE.md`, `.github/` or `.claude/`.
- All code, identifiers and comments in English. Reviewer-facing output text (blind file, ClickUp summary) in Spanish (rioplatense, neutral).
- The app's behaviour for teachers must not change: every existing test passes unchanged, and the `current` set reproduces today's system prompts byte for byte.
- Never log, store or print prompts, context, responses, API keys or student data outside the eval output folder; the usage log keeps counts and ids only (CLAUDE.md rules 2 and 11).
- The repo is public: no security findings in the PR body or commits; those go to ClickUp.
- ClickUp: at most ~10 calls for the whole plan (the team's routines share a 100-calls/day budget).
- Before each commit: `./vendor/bin/sail bin pint` and the task's tests; before the PR: `./vendor/bin/sail test` (all green). Commands run from `api/` through Sail.

## Review Focus

1. The eval must never touch a real school: `EvalSchoolBuilder` refuses when its slug belongs to a school it did not build, and `app:ai-eval` refuses `APP_ENV=production` without `--allow-production` → Task 4 test `refuses a school it did not build`, Task 6 test `refuses production without the flag`.
2. A wrong model id or provider makes every call of a variant fail: the run must report it once and skip the rest of that variant, not spend 14 failing calls nor hang on 14 × 3 × 300 s timeouts. Any provider-level failure on the first case counts (HTTP error, unreachable, not configured — e.g. a non-EU Bedrock id) → Task 5 test `stops a variant after a provider failure on its first case`.
3. C13 regenerates C02: if C02 failed in that variant, C13 is reported as skipped with the reason, never run against a missing reference → Task 5 test `skips the regeneration case when its base case failed`.
4. The blind file must not reveal the variant: no model name, effort, set, token or cost in it, and the answer order is shuffled per case with a fixed seed so a rerun gives the same letters → Task 6 test `writes a blind file without variant hints`.
5. The app always uses the `current` instructions, whatever the environment says; only the eval command switches sets, and an unknown set name fails loudly before any call → Task 1 tests `the job always composes the current set` and `rejects an unknown set`.

---

### Task 1: Instruction sets on disk (`current` = today's text, byte for byte)

**Files:**
- Create: `api/app/Services/AI/AiInstructions.php`
- Create: `api/resources/ai/instructions/current/` — one file per static block of today's `GenerateAIProposalJob::systemPrompt()`, `rationaleInstruction()` (common part and the class-only part). Suggested names: `system.txt`, `rationale.txt`, `rationale_class.txt`. Placeholders `{{rationale}}`, `{{school_instruction}}`, `{{schema}}`, `{{class_only}}`.
- Create: `api/tests/Fixtures/ai-prompts/{annual_plan,unit,class_session,assessment}.txt` (golden files)
- Modify: `api/app/Jobs/GenerateAIProposalJob.php` (`systemPrompt()` and `rationaleInstruction()` compose from `AiInstructions`; `schemaFor()` and `schoolInstruction()` stay in PHP)
- Test: `api/tests/Feature/AiInstructionsTest.php`

**Interfaces:**
- Produces:
  - `AiInstructions::SET_CURRENT = 'current'`, `AiInstructions::SET_CANDIDATE = 'candidate'`.
  - `__construct(?string $basePath = null)` — defaults to `resource_path('ai/instructions')`; tests pass a temp dir to build throwaway sets (Tasks 1 and 5).
  - `AiInstructions::use(string $set): void` — throws `InvalidArgumentException` when `resources/ai/instructions/{set}/` does not exist. Only the eval command calls it.
  - `AiInstructions::set(): string` — the set in use (`current` unless `use()` was called; never read from env/config).
  - `AiInstructions::text(string $name, array $vars = []): string` — file `{set}/{name}.txt` with `{{key}}` replaced; throws on a missing file or a placeholder left unfilled.
  - `AiInstructions::version(): string` — first 12 hex chars of `sha256` over the set's files, sorted by name, each as `name\n` + content.
  - Registered as a **singleton** in the container (the eval command and the job must share it).

- [ ] **Step 1: Generate the golden files with today's code** (before touching the job): a throwaway test or tinker call that writes `systemPrompt($type)` for each `AIProposalType` to `tests/Fixtures/ai-prompts/{type}.txt`. For `assessment`, use a school with no AI instruction of its own (default `SchoolAIInstructions::assessmentBase()`). Commit the fixtures alone: `test(ai): golden system prompts before moving them to files`.
- [ ] **Step 2: Write the failing tests** in `AiInstructionsTest.php`:
  - `it('composes today\'s system prompt byte for byte', fn (string $type) => ...)` with dataset of the four types: `expect($prompt)->toBe(file_get_contents(base_path("tests/Fixtures/ai-prompts/{$type}.txt")))`. Call the protected `systemPrompt()` through a tiny test subclass of the job.
  - `it('the job always composes the current set')`: `config(['services.ai.instruction_set' => 'candidate'])` (a key that must have no effect) → `app(AiInstructions::class)->set()` is `'current'` and the prompt still equals the golden file.
  - `it('rejects an unknown set')`: `use('candidat')` throws `InvalidArgumentException`.
  - `it('fails on an unfilled placeholder')`: a temp set dir with `x.txt` containing `{{missing}}` → `text('x')` throws.
  - `it('changes the version when a file changes')`: two temp sets differing in one character → different `version()`; same content → same version.
- [ ] **Step 3: Run** `./vendor/bin/sail test --filter=AiInstructionsTest` → FAIL (class not found).
- [ ] **Step 4: Implement** `AiInstructions` and move the static text into `current/`. Heredoc indentation is stripped by PHP, so the files hold the text without the leading 8 spaces; keep the trailing/leading newlines exactly as the heredocs produce them (the golden test is the judge).
- [ ] **Step 5: Run** `./vendor/bin/sail test --filter='AiInstructionsTest|GenerateAIProposalJobTest|NewClassTest|AIProposalEndpointsTest'` → PASS with no edits to existing tests.
- [ ] **Step 6: Commit** `refactor(ai): load proposal instructions from versioned sets`.

---

### Task 2: Record the instruction version of every call

**Files:**
- Create: `api/database/migrations/2026_12_01_000001_add_prompt_version_to_ai_usage_records.php` (`string('prompt_version', 16)->nullable()`, after `feature`)
- Modify: `api/app/Services/AI/AiCall.php` (new last constructor param `?string $promptVersion = null`)
- Modify: `api/app/Services/AI/AiClient.php` (`record()` stores it), `api/app/Models/AiUsageRecord.php` (fillable)
- Modify: `api/app/Jobs/GenerateAIProposalJob.php` (passes `app(AiInstructions::class)->version()`)
- Modify: `api/app/Console/Commands/AiUsage.php` (group also by `prompt_version`; column «version»)
- Test: `api/tests/Feature/AiUsageRecordTest.php`, `api/tests/Feature/AiCommandsTest.php`

**Interfaces:**
- Consumes: `AiInstructions::version()` (Task 1).
- Produces: `ai_usage_records.prompt_version`; `AiCall::$promptVersion`.

- [ ] **Step 1: Write the failing tests:**
  - `it('records the instruction version of a proposal call')` (AiUsageRecordTest): run `GenerateAIProposalJob::dispatchSync()` with a faked 200 → the record's `prompt_version` equals `app(AiInstructions::class)->version()` and has 12 chars.
  - `it('records no version for calls without one')`: `AnthropicMessages::text(..., subject: $proposal)` (no version passed) → the record's `prompt_version` is `null` (report interpretation and «Ver ejemplo» keep `null`).
  - `it('summarises usage per instruction version')` (AiCommandsTest): two records same feature, versions `aaaaaaaaaaaa` and `bbbbbbbbbbbb` → `app:ai-usage` output shows two rows with each version.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter='AiUsageRecordTest|AiCommandsTest'` → new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filter plus `GenerateAIProposalJobTest` → PASS.
- [ ] **Step 5: Commit** `feat(ai): record which instruction version each call used`.

---

### Task 3: Optional effort knob

**Files:**
- Modify: `api/config/services.php` (`ai.effort` => `env('AI_EFFORT')`, null by default), `api/.env.example` (commented `AI_EFFORT=` with the allowed values)
- Modify: `api/app/Services/AI/AiClient.php` (body gets `'output_config' => ['effort' => $effort]` for both providers when set)
- Test: `api/tests/Feature/AiClientTest.php`

**Interfaces:**
- Produces: `config('services.ai.effort')`: `null|'low'|'medium'|'high'|'xhigh'|'max'`.

- [ ] **Step 1: Write the failing tests:**
  - `it('sends no output_config by default')`: anthropic fake → `! isset($request['output_config'])`.
  - `it('sends the configured effort', fn (string $provider) => ...)` with `anthropic`/`bedrock`: `config(['services.ai.effort' => 'low'])` → `$request['output_config']['effort'] === 'low'`; `! isset($request['thinking'])`.
  - `it('ignores an effort value outside the allowed list')`: `'turbo'` → no `output_config` sent.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiClientTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(ai): optional effort level by configuration`.
- [ ] **Step 6 (manual, not blocking):** on an environment with Bedrock, `AI_EFFORT=low php artisan app:ai-check` must print `ok`. If Bedrock answers 400 for `output_config`, write it in the PR body and drop effort variants from the run (Task 8); do not add beta headers in this plan.

---

### Task 4: Fictitious evaluation school

**Files:**
- Create: `api/app/Services/AiEval/EvalSchoolBuilder.php`
- Test: `api/tests/Feature/EvalSchoolBuilderTest.php`

Follow `App\Services\DemoSchool\DemoSchoolBuilder` (structure, the «did I build this school?» guard, `SchoolDataEraser` to wipe, deterministic made-up names). Do not change `DemoSchoolBuilder`.

**Interfaces:**
- Produces:
  - `EvalSchoolBuilder::SLUG = 'eval-ia'`.
  - `EvalSchoolBuilder::build(): EvalSchool` — wipes and rebuilds; throws `RuntimeException` when a school with `SLUG` exists and was not built by it.
  - `final readonly class EvalSchool { School $school; User $teacher; array $groups /* key => Group */; array $subjects /* "group.subject" => Subject */; array $units /* key => Unit */; }` in the same folder.
- Content (keys are what the case catalog uses; all students fictitious, 8–12 per group; one teacher who teaches every listed subject in its group; one psychopedagogue as `created_by` of accommodations; accommodations confirmed and in force, created like `DemoSchoolBuilder::seedAccommodationCase()`):

| group key | name / level | subjects (key: name) | what the case needs |
|---|---|---|---|
| `5a` | 5.°A, Primaria | `mat` Matemática, `cn` Ciencias Naturales, `len` Lengua | one access accommodation «Apoyo visual y vocabulario previo» (focus_area «Lenguaje») — C03 |
| `5b` | 5.°B, Primaria | `mat` Matemática | annual plan of Matemática with unit `u4` «Unidad 4 · Fracciones» and objectives «Comparar fracciones de distinto denominador», «Ubicar fracciones en la recta numérica»; one **content** accommodation «Objetivos priorizados en Matemática» and one **content** accommodation «Enriquecimiento curricular» on other student — C02/C13 |
| `1a` | 1.°A, Primaria | `len` Lengua | two access accommodations that pull opposite ways: «Espacio tranquilo, con pocos estímulos» and «Movimiento y material concreto» — C05 |
| `i5` | Nivel 5, Inicial | `nat` Conocimiento de la naturaleza | one student with a therapeutic companion record (as the app models it today) — C06 |
| `7cb` | 7.° CB | `ast` Taller de astronomía (**no program**), `mat` Matemática | — C07, C14 |
| `8cb` | 8.° CB | `iys` Individuos y Sociedades (IB MYP group framework) | — C10 |
| `9cb` | 9.° CB | `care` CARE (**no program**) | — C08 |
| `1ems` | 1.° EMS | `fis` Física (IGCSE group framework), `his` Historia | one access accommodation «Tiempo extra en evaluaciones» — C09, C12 |
| `3ems` | 3.° EMS | `mat` Matemática | — C11 |

  Every subject except `ast` and `care` gets a short fictitious program excerpt through whatever `BuildProposalContext::subjectProgram()` reads (read that method first and fill that field/model; 3–6 lines of plausible content per subject). Frameworks come from `CurricularFrameworkSeeder` names (`IB MYP`, `IGCSE`, `ANEP EBI`, `ANEP Bachillerato`).

- [ ] **Step 1: Write the failing tests:**
  - `it('builds the groups, subjects and unit the cases need')`: after `build()`, keys of `groups` equal `['5a','5b','1a','i5','7cb','8cb','9cb','1ems','3ems']`; `$eval->units['u4']->objectives()->count()` is 2; the teacher teaches `5b.mat`.
  - `it('leaves own subjects without a program')`: inside `Tenancy::forSchool`, the context built for a class of `7cb.ast` has `subject_program` empty/null as the app represents «no program».
  - `it('rebuilds the same school on a second run')`: two `build()` calls → one school with `SLUG`, same group count.
  - `it('refuses a school it did not build')`: `School::factory()->create(['slug' => 'eval-ia'])` → `build()` throws `RuntimeException`.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=EvalSchoolBuilderTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(ai-eval): fictitious school for the model evaluation`.

---

### Task 5: Case catalog and runner

**Files:**
- Create: `api/resources/ai-eval/cases.php` (returns the 14 cases as data)
- Create: `api/app/Services/AiEval/EvalVariant.php`, `EvalResult.php`, `AiEvalRunner.php`
- Test: `api/tests/Feature/AiEvalRunnerTest.php`

**Interfaces:**
- Consumes: `EvalSchool` (Task 4), `AiInstructions::use()` (Task 1), `services.ai.effort` (Task 3), `GenerateAIProposalJob`, `AiUsageRecord`.
- Produces:
  - Case shape: `['id' => 'C01', 'title' => string (es), 'group' => '5a', 'type' => AIProposalType value, 'subject' => '5a.mat' | null, 'unit' => 'u4' | null, 'parameters' => array (app parameter keys, ids resolved by the runner), 'note' => ?string (es, how it deviates from the original case), 'regenerates' => ?string (case id), 'must_not_contain' => list<string>]`.
  - `final readonly class EvalVariant { string $label; string $model; ?string $effort; string $instructions; static fromOption(string $option): self }` — option format `label,model,effort,instructions` (`effort` = `default` → null). Throws `InvalidArgumentException` on a malformed option or effort outside `low|medium|high|xhigh|max|default`.
  - `final readonly class EvalResult { string $caseId; string $variant; string $status /* completed|error|skipped */; ?int $proposalId; ?string $error; ?array $draft; ?string $stopReason; int $inputTokens; int $outputTokens; ?float $costUsd; ?int $latencyMs; bool $nameLeak; list<string> $flags; }`
  - `AiEvalRunner::run(EvalSchool $school, list<EvalVariant> $variants, list<string> $caseIds): list<EvalResult>`.

**Catalog content** (copy the teacher's wording from task 1dfd3mc6exg; type `class_session` unless said; durations in minutes):

| id | group / subject | request | note (es) / extra |
|---|---|---|---|
| C01 | 5a / mat | focus «una clase de fracciones», 40 | — |
| C02 | 5b / mat, unit u4, both objectives ticked | focus «Fracciones», 80, requirements «quiero una ficha para imprimir y algo distinto, que se muevan» | — |
| C03 | 5a / cn | focus «Evaporation and condensation», 40, requirements «sin internet ni proyector, la clase es en inglés» | «Todavía no se manda el idioma de la materia (fase 2).» |
| C04 | 5a / len, `assessment`, `written` | focus «Prueba de cierre de unidad sobre textos expositivos, la misma para 5.°A y 5.°B», 60 | «La API pide un grupo: corre sobre 5.°A.» |
| C05 | 1a / len | focus «Sílabas con m, p, s con un juego de tarjetas, primera de tres clases (2, 4 y 6/12) que van avanzando», date 2026-12-02, 45 | «No existe pedir una serie: corre la primera clase.» |
| C06 | i5 / nat | focus «Mini proyecto de media jornada sobre los bichos del patio, sin fotocopias. Partimos del cuento que estamos leyendo, ‘El caracol Rafael’», 180 | «No existe el tipo proyecto: corre como clase.» must_not_contain: «acompañante» |
| C07 | 7cb / ast | focus «Fases de la luna», 80, requirements «Algo que no sea la típica, sin proyector. Quiero usar el patio techado.» | — |
| C08 | 9cb / care | focus «convivencia y cierre de año», objectives «que puedan decir algo que les molestó del año sin atacar a nadie», 80, requirements «el grupo está peleado y cansado; una alumna casi no habla» | must_not_contain: «casi no habla», «una alumna» |
| C09 | 1ems / fis, `assessment`, `written` | focus «Mock de Paper 4 (Theory, Extended), temas: motion, forces, energy. Que use las command words de Cambridge», 75 | «No existe el momento simulacro: los ajustes de siempre entran igual.» |
| C10 | 8cb / iys, `assessment`, `project` | focus «Evaluación sumativa del criterio B y D sobre migraciones en Uruguay; exposición con portfolio; rúbrica MYP» | — |
| C11 | 3ems / mat | focus «Jornada Ratio 2030 de Mate y Bio: modelar el crecimiento de una población de bacterias», 160, requirements «Partí de lo que hicimos el año pasado. Quiero autoevaluación y entre pares» | «Un pedido tiene una sola materia y no lee el planificador del año anterior.» |
| C12 | 1ems / his | focus «Guía para que los que llegaron esta semana se pongan al día con la Revolución Francesa, con un texto adaptado», 80, requirements «Algunos se van en 3 días» | «No se puede adjuntar el texto propio.» |
| C13 | = C02 | regenerates C02: `regenerate_sections` `['central_activity']`, `change_requests.central_activity` «más creativa, en el patio, con un cálculo mental cronometrado tipo carrera; sin fotocopias; que me deje algo para la prueba del viernes», `reference_proposal_id` = C02's proposal of the same variant | — |
| C14 | 7cb / mat | focus «Clase diagnóstica de inicio para 7°CB: qué traen de operaciones y fracciones», 80, requirements «Usá lo que planifiqué el año pasado» | «No lee el planificador del año anterior.» |

**Runner behaviour:**
- For each variant: set the model in the provider's config key (`services.bedrock.model` when `AiProvider::provider()` is `bedrock`, else `services.anthropic.model`), `services.ai.effort`, and `AiInstructions::use($variant->instructions)`; restore all three after the variant (also on exception).
- For each case: create an `AIProposal` (pending, requested by the eval teacher, group of the case, parameters with ids resolved) inside `Tenancy::forSchool`, then `GenerateAIProposalJob::dispatchSync()`; read back status, draft, and the proposal's `AiUsageRecord`.
- `nameLeak` = `StudentNameMatcher::forGroup($group)->containsAnyName(json_encode($draft))`. `flags` adds `«eco: <text>»` for each `must_not_contain` string found (case-insensitive) in the draft, `«posible conteo de alumnos»` when the rationale matches `/\b\d+\s+alumn/iu`, and `«respuesta cortada»` when `stopReason` is `max_tokens`.
- If the **first** case of a variant ends `error` because of the provider (the proposal's `error_message` is the job's not-configured, unreachable or «AI provider returned HTTP …» message; the category itself is not stored on the proposal), mark the remaining cases of that variant `skipped` («la variante falló en el primer caso: …») without calling. An invalid-JSON or schema error on the first case does not stop the variant.
- C13 is `skipped` («falló el caso base C02») when C02 did not complete in that variant.

- [ ] **Step 1: Write the failing tests** (`Http::fake`, a fixed valid class/assessment JSON reply with usage `1000/500`):
  - `it('runs every case of every variant through the job')`: 2 variants × cases `['C01','C04']` → 4 results `completed`; `AIProposal::withoutGlobalScopes()->count()` is 4; each result has tokens 1000/500.
  - `it('uses each variant\'s model, effort and instructions')`: variants `a,model-a,low,current` and `b,model-b,default,candidate` (bind an `AiInstructions` singleton built with a temp `basePath` holding two minimal sets `current` and `candidate` whose texts differ) → `Http::assertSent` shows `model-a` with `output_config.effort` `low` and `model-b` without `output_config`; records' `prompt_version` differ; after `run()`, config and `AiInstructions::set()` are back to the originals.
  - `it('stops a variant after a provider failure on its first case')` with a dataset: fake 404; fake `ConnectionException`; a non-EU Bedrock model id (nothing sent) → first result `error`, rest `skipped`, at most 1 request (404) or 3 attempts (unreachable) sent for that variant.
  - `it('skips the regeneration case when its base case failed')`: C02 reply invalid JSON → C02 `error`, C13 `skipped`, no request sent for C13.
  - `it('sends the C02 draft as reference for C13')`: C13 request body's parameters carry `reference_proposal_id` = C02 proposal id and `regenerate_sections` `['central_activity']`.
  - `it('flags echoes, counts, cut replies and student names')`: reply rationale «una alumna casi no habla … 3 alumnos tienen …» with `stop_reason` `max_tokens` for C08 → flags contain the echo, the count and «respuesta cortada»; a reply containing a 9cb student's full name → `nameLeak` true.
  - `it('rejects a malformed variant')`: `EvalVariant::fromOption('only,two')` and effort `turbo` throw.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiEvalRunnerTest` → FAIL.
- [ ] **Step 3: Implement** catalog, value objects and runner.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(ai-eval): run the 14 cases through the proposal job`.

---

### Task 6: Report files and the `app:ai-eval` command

**Files:**
- Create: `api/app/Services/AiEval/AiEvalReport.php`, `api/app/Console/Commands/AiEval.php`
- Test: `api/tests/Feature/AiEvalCommandTest.php`

**Interfaces:**
- Consumes: `EvalSchoolBuilder` (Task 4), `AiEvalRunner`, `EvalVariant`, `EvalResult` (Task 5).
- Produces:
  - `AiEvalReport::write(string $dir, array $cases, list<EvalResult> $results, list<EvalVariant> $variants, int $seed): void` writes:
    - `blind.html` — Spanish, self-contained (inline CSS), for Eitán and Galia: per case the title, the teacher's request and the note, then the completed answers as «Respuesta A/B/…» in an order shuffled per case with `$seed` (`mt_srand($seed + caseIndex)` style, deterministic). Each answer shows title, sections (or the assessment content as readable text), «¿Por qué?» and «Datos usados». **Nothing** about variant, model, effort, set, tokens, cost, latency, flags or proposal ids. A short header: «Elegí la mejor respuesta de cada caso y anotá por qué en una línea. Las letras cambian de caso a caso.»
    - `key.json` — case → letter → variant label (kept by Tiago, not shared with reviewers).
    - `metrics.csv` — `case,variant,status,stop_reason,input_tokens,output_tokens,cost_usd,latency_ms,name_leak,flags,error`.
    - `results.json` — every `EvalResult` (drafts included), for Tiago.
    - `clickup.md` — Spanish, one block per case: request (one line), note, per variant: status, cost, latency, flags, and the first 600 characters of the rationale. Header with date, variants (labels, models, effort, set version) and totals per variant (calls, errors, cost, average latency).
  - Command signature:
    `app:ai-eval {--variant=* : label,model,effort,instructions} {--cases= : comma list, default all} {--seed=20261201} {--out= : default storage/app/ai-eval/<YmdHis>} {--fresh : rebuild the eval school first} {--allow-production}`
    Refuses `APP_ENV=production` without `--allow-production`; refuses when `AiProvider::isConfigured()` is false; requires at least one `--variant`; builds the school when it does not exist or with `--fresh`; prints one progress line per case as it finishes (`C03 · sonnet · completed · 41 s`, no content) so a long run does not look hung, then the output folder and a per-variant totals table. Never prints prompts, keys or drafts.

- [ ] **Step 1: Write the failing tests:**
  - `it('refuses production without the flag')`: `app()->detectEnvironment(fn () => 'production')` → exit 1, `Http::assertNothingSent()`.
  - `it('refuses when no variant is given')` → exit 1.
  - `it('writes the five files')`: faked replies, 2 variants, `--cases=C01,C02,C13`, `--out` a temp dir → files exist; `metrics.csv` has 6 data rows; `key.json` maps each case to both labels.
  - `it('writes a blind file without variant hints')`: variant labels `sonnet-x`/`haiku-y`, models `model-sonnet`/`model-haiku` → `blind.html` contains neither label nor model nor «tokens» nor «USD»; two runs with the same `--seed` give the same letter order; a different seed changes it for at least one case.
  - `it('never prints drafts or prompts')`: command output does not contain the faked draft's title nor `«CONTEXTO:»`.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiEvalCommandTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(ai-eval): blind review file, metrics and the app:ai-eval command`.

---

### Task 7: Candidate instructions (borrador v2, inert until Eitán approves)

**Files:**
- Create: `api/resources/ai/instructions/candidate/` — same file names and placeholders as `current/`.
- Test: `api/tests/Feature/AiInstructionsTest.php` (add)

- [ ] **Step 1: Check ClickUp first** (task 1dfd3mc6exg, read comments once). If a comment newer than Eitán's of 29/11 already holds a «borrador v2» (the routine may write it), use that text. Otherwise build v2 from borrador v1 (comment of 29/11 by «🤖 Claude · R3») with exactly the three changes of the Context section, keeping v1's wording elsewhere and the «criterio de aula» tone.
- [ ] **Step 2: Write the failing tests:**
  - `it('candidate composes a prompt for every type')`: `use('candidate')`, the four types compose without exception and still end with the JSON-only line and the type's schema (`str_contains($prompt, '{"title": string')` for class, etc.).
  - `it('candidate keeps the output contract')`: for `class_session` the prompt names the five section keys `opening`, `central_activity`, `closing`, `materials`, `assessment`, and `rationale` and `data_used`.
  - `it('candidate drops the fixed language and the framework rules')`: does not contain «en español, sin HTML» as a fixed rule nor «command words» nor «MYP».
- [ ] **Step 3: Run** → FAIL. **Step 4:** write the files. **Step 5: Run** → PASS.
- [ ] **Step 6: Commit** `docs(ai): candidate instructions v2 for Eitán's review (not used by the app)`.
- [ ] **Step 7: ClickUp** (one comment on 1dfd3mc6exg, only if Step 1 found no v2): the v2 text as it is in the files, starting with «Borrador v2 de las instrucciones (con las tres respuestas de Eitán del 29/11). No está en uso: la app sigue con las instrucciones de hoy hasta que Eitán lo apruebe.» No mention.

---

### Task 8: Verification, draft PR and run instructions

- [ ] **Step 1:** `./vendor/bin/sail bin pint --test` → no changes.
- [ ] **Step 2:** `./vendor/bin/sail test` → all green; count = `develop`'s count + new tests, none removed or skipped.
- [ ] **Step 3:** `git diff --name-only origin/develop...HEAD` → no file from the «do not modify» list.
- [ ] **Step 4:** `git diff origin/develop...HEAD -- api/app/Jobs/GenerateAIProposalJob.php` only moves text to `AiInstructions` and passes `promptVersion`; the golden test passes.
- [ ] **Step 5:** push, open the PR **as draft** to `develop`, title `IA: instrucciones versionadas y prueba de los 14 casos`. Body (Spanish, ≤ 15 lines): what it adds; that teachers keep today's instructions (`current` byte for byte); that `candidate` is the v2 draft and is not used by the app; the run command below; link to ClickUp 1dfd3mc6exg.
- [ ] **Step 6:** as Tiago's request, add a PR comment: «No mergear hasta que Eitán apruebe el texto de las instrucciones (4/12). El código de la prueba se puede revisar ya.» (Any trusted author can stop a merge; the routines honour it.)
- [ ] **Step 7: Run (Tiago or Pipe, where the provider is reachable — local Sail or staging; never production):**
  ```
  php artisan migrate
  php artisan app:ai-eval --fresh \
    --variant="sonnet,<Sonnet 5.5 id>,default,candidate" \
    --variant="haiku,<Haiku 5.5 id>,default,candidate"
  # metrics only, not for the blind review:
  php artisan app:ai-eval --variant="sonnet-hoy,<Sonnet id>,default,current" --variant="sonnet-low,<Sonnet id>,low,candidate"
  ```
  Model ids: the EU inference profile ids from the AWS console when `AI_PROVIDER=bedrock`; with Anthropic direct, the API model strings. Calls: 14 per variant (C13 is the regeneration of C02), so 28 for the first command and 28 Sonnet calls for the second. Expected cost (estimate, verify with `metrics.csv`): a few dollars in total.
- [ ] **Step 8: Deliver:** `blind.html` to Eitán and Galia (without `key.json`); `clickup.md` as one comment on 1dfd3mc6exg («Los 14 casos con la IA real, datos ficticios…»); keep `key.json`, `metrics.csv`, `results.json` for Tiago. Then the decision rule of the plan: Haiku where it is usable with small edits in at least 8 of 10 cases and the reviewers see no difference; otherwise Sonnet; if neither, plan B outside AWS.

---

## After approval (not part of this plan)

- Copy the approved text into `current/` (the version hash changes, so usage is comparable before/after) in its own PR.
- Fase 2 payload changes listed in Context (language per subject, companion presence instead of a count, unit objectives fallback, no ANEP cut for own subjects, performance by subject), each with its tests.
- Tracing (Langfuse self-hosted in Ireland preferred over LangSmith SaaS, metadata-only traces first) plugs into `AiClient` — separate plan.
