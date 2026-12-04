# AI Provider (Anthropic or Bedrock EU) + Usage Log — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Resumen (es):** Fase 0 del plan de IA de Aula+ (Tiago, 29/11/2026). Los dos procesos que llaman a la IA pasan a usar un cliente único que, según `AI_PROVIDER`, llama a Anthropic directo (como hoy) o a Claude en Amazon Bedrock UE (Irlanda). Cada llamada deja un registro con modelo, tokens, costo estimado y demora, sin contenido. Sin dependencias nuevas. Por defecto todo sigue como hoy: los tests existentes no deberían cambiar.

**Goal:** Let staging switch between Anthropic direct, Bedrock Haiku 5.5 and Bedrock Sonnet 5.5 by env vars only, and record tokens, estimated cost and latency of every AI call.

**Architecture:** A new `App\Services\AI\AiClient` owns the HTTP call to the provider. It takes an `AiCall` (prompts, limits, retry policy, optional subject model) and returns an `AiCallResult` (outcome, text, status, usage, latency). Both jobs (`GenerateAIProposalJob`, `InterpretReportDocument`) keep their prompts, parsing and error messages and only swap the HTTP block for `AiClient::send()`. When the call has a subject, the client writes one `AiUsageRecord` row (tenant-scoped, no prompt or response content). Bedrock is reached with plain HTTP: `POST https://bedrock-runtime.{region}.amazonaws.com/model/{modelId}/invoke` with `Authorization: Bearer <Bedrock API key>`; the body is the Anthropic Messages body without `model` and with `anthropic_version: bedrock-2023-05-31`; the response body has the same shape as Anthropic's (`content.0.text`, `usage`).

**Tech Stack:** Laravel 13, PHP 8.3, Laravel HTTP client (`Http`), Pest, PostgreSQL (tests on SQLite in memory), Sail.

**Spec:** This plan's "Context" section below, which condenses `IA-en-Aulaplus-plan-de-implementacion.pdf` (Tiago, 29/11/2026), Fase 0. Executors read the whole plan, including Context.

## Context (decisions already taken — do not reopen)

- Provider is chosen by `AI_PROVIDER` = `anthropic` (default, current behavior) or `bedrock`.
- Bedrock region `eu-west-1`; the model id is the EU cross-region inference profile copied from the AWS console (e.g. an id starting with `eu.anthropic.`). Never hardcode model ids in code. Data residency is enforced, not trusted: a Bedrock model whose id (or the last `/` segment of an inference-profile ARN) does not start with `eu.` makes the provider "not configured", so a pasted `us.` or `global.` profile can never send data outside the EU.
- Auth for Bedrock in this phase: a Bedrock API key (bearer token) only for staging. Short-lived AWS credentials come in a later phase; do not build them now.
- No new Composer dependency (the AWS SDK is installed for files, but this plan does not use it: plain HTTP keeps both providers testable with `Http::fake`).
- Default behavior must not change: with `AI_PROVIDER` unset, requests go to `https://api.anthropic.com/v1/messages` exactly as today.
- The usage log stores counts and ids only. Never prompts, context, responses, keys or student data (CLAUDE.md rules 2 and 11).
- Prices (USD per million tokens, Bedrock EU, from the 28/11 report; to be verified in the AWS console before using costs for decisions): Sonnet 5.5 input 2.20 / output 11.00; Haiku 5.5 input 0.11 / output 0.55. Cache read = 0.1 × input price; cache write = 1.25 × input price. These are Bedrock prices only: calls through Anthropic direct get no cost estimate (`null`), never a Bedrock price.

## Global Constraints

- Work on branch `claude/ai-provider-bedrock` from `develop`; open the PR to `develop` **as draft**.
- First commit: this plan, at `docs/superpowers/plans/2026-11-30-ai-provider-bedrock.md`.
- Do not modify `api/phpunit.xml`, `api/composer.json`, `api/composer.lock`, any `CLAUDE.md`, `.github/` or `.claude/`.
- All code, identifiers and comments in English; no user-facing text changes.
- New domain model uses `App\Models\Concerns\BelongsToSchool`.
- Never log, store or put in an exception message the API key or the Bearer header.
- Keep every existing error message string of both jobs byte-for-byte (tests and the adoption dashboard depend on them).
- Before each commit: `./vendor/bin/sail bin pint` and the task's tests; before the PR: `./vendor/bin/sail test` (all green).
- Commands run from `api/` through Sail.
- Possible overlap: ClickUp task 1dfd3mc6fy9 changes `BuildProposalContext` (redacting names). This plan does not touch that file; if both PRs touch `tests/Feature/GenerateAIProposalJobTest.php`, rebase and keep both.

## Review Focus

1. A Bedrock model id with `:` (e.g. `...-v1:0`) must be URL-encoded in the invoke path, or Bedrock answers 4xx → Task 2 test `encodes the bedrock model id in the path`.
2. A typo in `AI_PROVIDER` (e.g. `bedrok`) must make the AI "not available" (503 / `NOT_CONFIGURED`), never a 500 or a call to the wrong host → Task 1 test `is not configured for an unknown provider`.
3. A 200 response without `usage` (or with partial usage) must still complete the proposal; the record keeps zeros and the cost is computed from them → Task 3 test `records zero tokens when the response has no usage`.
4. If writing the usage record fails (table missing, DB hiccup), the AI result must still be saved and the call must not be repeated → Task 4 test `completes the proposal when the usage record cannot be written`.
5. The Bedrock key must never appear in logs or records, even on errors → Task 2 test `never puts the api key in the result` and Task 3 test `stores no content in the usage record`.
6. The usage-record insert runs inside `DB::transaction()` so that, under an outer transaction on PostgreSQL, a failed insert rolls back only its savepoint and does not abort the caller's transaction (SQLite tests cannot show this; review it by reading the code).
7. A non-EU Bedrock profile (`us.`, `global.`) must make the AI "not available" → Task 1 test `is not configured for a non-EU bedrock profile`.

---

### Task 1: Provider configuration

**Files:**
- Modify: `api/config/services.php` (add `ai` and `bedrock` blocks next to `anthropic`)
- Modify: `api/app/Support/AiProvider.php`
- Modify: `api/.env.example` (AI section, after `ANTHROPIC_MODEL`)
- Test: `api/tests/Feature/AiProviderTest.php`

**Interfaces:**
- Produces:
  - `config('services.ai.provider')`: `'anthropic'|'bedrock'|string`, default `'anthropic'` (`env('AI_PROVIDER', 'anthropic')`).
  - `config('services.ai.prices')`: `array<string, array{input: float, output: float}>` keyed by a model-family substring: `'sonnet-5-5' => ['input' => 2.20, 'output' => 11.00]`, `'haiku-5-5' => ['input' => 0.11, 'output' => 0.55]`.
  - `config('services.bedrock')`: `['api_key' => env('BEDROCK_API_KEY'), 'region' => env('BEDROCK_REGION', 'eu-west-1'), 'model' => env('BEDROCK_MODEL')]`.
  - `AiProvider::provider(): string` — the configured provider value.
  - `AiProvider::model(): ?string` — `services.anthropic.model` or `services.bedrock.model` depending on provider; `null` for an unknown provider.
  - `AiProvider::isConfigured(): bool` — anthropic: key and model filled; bedrock: api_key, region and model filled and the model is an EU profile (id, or last `/` segment of an ARN, starts with `eu.`); any other provider: false.
  - Constants `NOT_CONFIGURED` and `UNAVAILABLE` unchanged.

- [ ] **Step 1: Write the failing tests** in `AiProviderTest.php`:
  - `it('defaults to anthropic configured from the anthropic env')`: with phpunit's env (`test-key`/`test-model`) → `provider()` is `'anthropic'`, `model()` is `'test-model'`, `isConfigured()` true.
  - `it('uses the bedrock model when the provider is bedrock')`: `config(['services.ai.provider' => 'bedrock', 'services.bedrock.api_key' => 'k', 'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5'])` → `model()` is `'eu.anthropic.claude-sonnet-5-5'`, `isConfigured()` true.
  - `it('is not configured for bedrock without an api key')`: bedrock, model set, `api_key` null → false.
  - `it('is not configured for a non-EU bedrock profile')`: bedrock with key, model `us.anthropic.claude-sonnet-5-5` → false; `global.anthropic.claude-sonnet-5-5` → false; ARN `arn:aws:bedrock:eu-west-1:123456789012:inference-profile/eu.anthropic.claude-sonnet-5-5` → true.
  - `it('is not configured for an unknown provider')`: provider `'bedrok'` → `isConfigured()` false, `model()` null.
  - `it('answers 503 when the provider is unknown')`: provider `'bedrok'`, teacher posts to `/groups/{group}/assistant/generate` with a valid body (reuse the setup of the existing 503 test in `AIProposalEndpointsTest.php`) → status 503.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiProviderTest` → FAIL (`provider` undefined).
- [ ] **Step 3: Implement** the config blocks and the three static methods. In `.env.example` add, with one-line English comments: `AI_PROVIDER=anthropic`, `BEDROCK_API_KEY=`, `BEDROCK_REGION=eu-west-1`, `BEDROCK_MODEL=` (comment: "EU inference profile id copied from the AWS console").
- [ ] **Step 4: Run** `./vendor/bin/sail test --filter='AiProviderTest|AIProposalEndpointsTest|ReportDocumentTest'` → PASS.
- [ ] **Step 5: Commit** `feat(ai): choose the AI provider by configuration`.

---

### Task 2: `AiClient` — one call, two providers

**Files:**
- Create: `api/app/Services/AI/AiCall.php`, `api/app/Services/AI/AiCallResult.php`, `api/app/Services/AI/AiUsage.php`, `api/app/Services/AI/AiClient.php`
- Create: `api/app/Enums/AiCallOutcome.php`
- Test: `api/tests/Feature/AiClientTest.php`

**Interfaces:**
- Consumes: `AiProvider::provider()`, `AiProvider::model()` (Task 1).
- Produces:
  - `enum AiCallOutcome: string { case Ok = 'ok'; case HttpError = 'http_error'; case Unreachable = 'unreachable'; }`
  - `final readonly class AiCall` — constructor `(string $feature, string $system, string $userMessage, int $maxTokens, int $timeoutSeconds, int $attempts = 1, int $retryBackoffMs = 1000, ?int $connectTimeoutSeconds = null, ?Illuminate\Database\Eloquent\Model $subject = null)`. `$feature` is a short code: `proposal.<AIProposalType value>`, `report_interpretation` or `check`.
  - `final readonly class AiUsage` — `(int $inputTokens = 0, int $outputTokens = 0, int $cacheCreationInputTokens = 0, int $cacheReadInputTokens = 0)` plus `static fromResponse(mixed $usage): self` (reads `input_tokens`, `output_tokens`, `cache_creation_input_tokens`, `cache_read_input_tokens`; missing or non-int → 0).
  - `final readonly class AiCallResult` — `(AiCallOutcome $outcome, ?string $text, ?int $httpStatus, AiUsage $usage, int $latencyMs, string $provider, ?string $model)` plus `ok(): bool`.
  - `class AiClient` (container-resolved) — `send(AiCall $call): AiCallResult`.

Behavior `send()` must have:
- anthropic: `POST https://api.anthropic.com/v1/messages`, headers `x-api-key`, `anthropic-version: 2023-06-01`, `content-type: application/json`; body `{model, max_tokens, system, messages: [{role: user, content: userMessage}]}` — identical to today's jobs.
- bedrock: `POST https://bedrock-runtime.{region}.amazonaws.com/model/{rawurlencode(model)}/invoke`, headers `Authorization: Bearer {api_key}`, `content-type: application/json`, `accept: application/json`; body `{anthropic_version: "bedrock-2023-05-31", max_tokens, system, messages}` (no `model` key).
- Request chain mirrors today's: `->connectTimeout($c)` only when set; `->timeout($t)`; `->retry($attempts, $backoff, throw: false)` only when `$attempts > 1`.
- `ConnectionException` → outcome `Unreachable`, `httpStatus` null, `text` null. Failed response → `HttpError` with its status. Success → `Ok`, `text = $response->json('content.0.text')` (may be null), usage from `$response->json('usage')`.
- `latencyMs` measured with `hrtime(true)` around the whole send including retries.
- Never logs anything itself (the jobs keep their own logging).

- [ ] **Step 1: Write the failing tests** in `AiClientTest.php` (use `Http::fake`, `Http::assertSent`):
  - `it('sends the anthropic request as the jobs do today')`: fake `api.anthropic.com/*` 200 with `{content:[{type:text,text:'hola'}], usage:{input_tokens:12, output_tokens:5}}` → result `ok()`, `text` `'hola'`, `usage->inputTokens` 12, `outputTokens` 5, `provider` `'anthropic'`, `model` `'test-model'`; assert sent URL `https://api.anthropic.com/v1/messages`, header `x-api-key` = `test-key`, `$request['model'] === 'test-model'`, `$request['max_tokens'] === 100`.
  - `it('sends the bedrock request with a bearer key and no model in the body')`: provider bedrock, region `eu-west-1`, model `eu.anthropic.claude-sonnet-5-5`, key `bedrock-test-key`; fake `bedrock-runtime.eu-west-1.amazonaws.com/*` 200 → assert URL `https://bedrock-runtime.eu-west-1.amazonaws.com/model/eu.anthropic.claude-sonnet-5-5/invoke`, header `Authorization` = `Bearer bedrock-test-key`, `$request['anthropic_version'] === 'bedrock-2023-05-31'`, `! isset($request['model'])`, `$request['system']` and `$request['messages'][0]['content']` equal the call's prompts.
  - `it('encodes the bedrock model id in the path')`: model `eu.anthropic.claude-haiku-5-5-v1:0` → sent URL ends with `/model/eu.anthropic.claude-haiku-5-5-v1%3A0/invoke`.
  - `it('retries the given number of attempts on a connection error')`: fake throws `ConnectionException` and counts → `attempts: 3` gives 3 calls and outcome `Unreachable`; `attempts: 1` gives 1 call. Use `retryBackoffMs: 0` so the test does not sleep.
  - `it('returns the http status on a failed response')`: 429 → outcome `HttpError`, `httpStatus` 429, `text` null.
  - `it('never puts the api key in the result')`: bedrock with key `secret-xyz`, fake 500 with body `{"message":"secret-xyz"}` → `str_contains(serialize($result), 'secret-xyz')` is false.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiClientTest` → FAIL (class not found).
- [ ] **Step 3: Implement** the enum, the three value objects and `AiClient::send()` as described.
- [ ] **Step 4: Run** `./vendor/bin/sail test --filter=AiClientTest` → PASS.
- [ ] **Step 5: Commit** `feat(ai): add an AI client for Anthropic and Bedrock`.

---

### Task 3: Usage record and cost estimate

**Files:**
- Create: `api/database/migrations/2026_11_30_000001_create_ai_usage_records_table.php`
- Create: `api/app/Models/AiUsageRecord.php`
- Create: `api/app/Services/AI/AiPricing.php`
- Modify: `api/app/Services/AI/AiClient.php` (record after each call that has a subject)
- Test: `api/tests/Feature/AiUsageRecordTest.php`

**Interfaces:**
- Consumes: `AiCall`, `AiCallResult`, `AiUsage`, `AiCallOutcome` (Task 2); `services.ai.prices` (Task 1).
- Produces:
  - Table `ai_usage_records`: `id`; `school_id` (foreignId, constrained, cascadeOnDelete); `feature` string(64); `nullableMorphs('subject')`; `provider` string(32); `model` string(191) nullable; `outcome` string(16); `http_status` unsignedSmallInteger nullable; `input_tokens`, `output_tokens`, `cache_creation_input_tokens`, `cache_read_input_tokens` unsignedInteger default 0; `estimated_cost_usd` decimal(12,6) nullable; `latency_ms` unsignedInteger; `timestamps`; index on (`school_id`, `created_at`). No text/JSON content column.
  - `AiUsageRecord` model: `use BelongsToSchool`; casts `outcome` → `AiCallOutcome`, `estimated_cost_usd` → `decimal:6`; `subject(): MorphTo`.
  - `AiPricing::estimateUsd(string $provider, ?string $model, AiUsage $usage): ?float` — `null` unless `$provider === 'bedrock'`; then the first price entry whose key is a substring of `$model`; `null` when no match or model null. Formula: `(input × in + output × out + cacheRead × in × 0.1 + cacheCreation × in × 1.25) / 1_000_000`, rounded to 6 decimals.
  - `AiClient::send()` writes one record when `$call->subject !== null`, after the HTTP outcome is known, with `school_id` taken from `$call->subject->school_id`. The insert runs inside `DB::transaction(fn () => ...)` (a savepoint when an outer transaction exists, so a failed insert cannot abort it on PostgreSQL), and that is wrapped in `try/catch (Throwable)`; on failure it logs `Log::warning('ai.usage_record_failed', ['feature' => ..., 'error' => $e::class])` and returns the result unchanged.

- [ ] **Step 1: Write the failing tests** in `AiUsageRecordTest.php` (subject: an `AIProposal` built like `pendingProposal()` in `GenerateAIProposalJobTest.php`; run the send inside `Tenancy::forSchool($proposal->school, ...)`):
  - `it('estimates the cost from the model family')`: `AiPricing::estimateUsd('bedrock', 'eu.anthropic.claude-sonnet-5-5', new AiUsage(1_000_000, 100_000))` → `3.3`; Haiku `(1_000_000, 1_000_000)` → `0.66`; cache: Sonnet `new AiUsage(0, 0, 1_000_000, 1_000_000)` → `2.2 * 1.25 + 2.2 * 0.1` = `2.97`; unknown model `'test-model'` → `null`; provider `'anthropic'` with the Sonnet id → `null`.
  - `it('records one usage row for a call with a subject')`: fake anthropic 200 with usage 1200/300 → one row with `feature` `proposal.unit`, `subject_id` = proposal id, `school_id` = proposal school, `provider` `anthropic`, `outcome` `ok`, tokens 1200/300, `latency_ms` ≥ 0.
  - `it('records failed calls with their status')`: fake 500 → row `outcome` `http_error`, `http_status` 500; fake `ConnectionException` → `outcome` `unreachable`, `http_status` null.
  - `it('records zero tokens when the response has no usage')`: 200 without `usage` → tokens 0, call still `ok()`.
  - `it('records nothing for a call without a subject')`: `subject: null` → `AiUsageRecord::withoutGlobalScopes()->count()` is 0.
  - `it('stores no content in the usage record')`: system `'SYSTEM-MARK'`, user `'USER-MARK'`, response text `'RESPONSE-MARK'`, bedrock key `'KEY-MARK'` → `json_encode(DB::table('ai_usage_records')->first())` contains none of the four marks.
  - `it('keeps each school to its own usage records')`: rows for two schools → inside `Tenancy::forSchool($a, ...)`, `AiUsageRecord::count()` is only school A's.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiUsageRecordTest` → FAIL.
- [ ] **Step 3: Implement** the migration, model, `AiPricing` and the recording in `AiClient`.
- [ ] **Step 4: Run** `./vendor/bin/sail artisan migrate` then `./vendor/bin/sail test --filter='AiUsageRecordTest|AiClientTest|DemoSchoolCommandTest|DomainModelTenantIsolationTest'` → PASS (the demo-school eraser picks up the new `school_id` table automatically; that test proves it).
- [ ] **Step 5: Commit** `feat(ai): record tokens, cost and latency of every AI call`.

---

### Task 4: `GenerateAIProposalJob` uses `AiClient`

**Files:**
- Modify: `api/app/Jobs/GenerateAIProposalJob.php` (remove `ENDPOINT`, `ANTHROPIC_VERSION` and the `Http` block; keep `MAX_HTTP_ATTEMPTS`, `RETRY_BACKOFF_MS`, `HTTP_TIMEOUT_SECONDS`, `MAX_TOKENS`)
- Test: `api/tests/Feature/GenerateAIProposalJobTest.php` (add tests; existing ones must pass unchanged)

**Interfaces:**
- Consumes: `AiClient::send(AiCall): AiCallResult` (Task 2), recording (Task 3).
- Produces: nothing new for later tasks.

Mapping (keep every message string exactly):
- `handle()` gets `AiClient $client` injected next to `BuildProposalContext`.
- Call: `new AiCall(feature: 'proposal.'.$this->proposal->type->value, system: systemPrompt, userMessage: userPrompt, maxTokens: self::MAX_TOKENS, timeoutSeconds: self::HTTP_TIMEOUT_SECONDS, attempts: self::MAX_HTTP_ATTEMPTS, retryBackoffMs: self::RETRY_BACKOFF_MS, subject: $this->proposal)`.
- `Unreachable` → `markError('Could not reach the AI provider after retries.', 'provider_unreachable')`.
- `HttpError` → `markError("AI provider returned HTTP {$status}.", 'provider_error')`.
- `Ok` → `parse($result->text, ...)` as today.

- [ ] **Step 1: Write the failing tests** (append to `GenerateAIProposalJobTest.php`):
  - `it('generates through bedrock when bedrock is the provider')`: bedrock config (key, region `eu-west-1`, model `eu.anthropic.claude-haiku-5-5`); fake `bedrock-runtime.eu-west-1.amazonaws.com/*` 200 with `anthropicText(json_encode($validUnit))` → proposal `Completed`; `Http::assertNotSent` to `api.anthropic.com`.
  - `it('leaves a usage record for the proposal')`: anthropic 200 with usage → one `AiUsageRecord` with `subject_id` = proposal id and `feature` `proposal.unit`.
  - `it('completes the proposal when the usage record cannot be written')`: `Schema::drop('ai_usage_records')`; valid 200 → proposal `Completed`, exactly one HTTP request sent.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=GenerateAIProposalJobTest` → the new bedrock test FAILS.
- [ ] **Step 3: Implement** the swap.
- [ ] **Step 4: Run** `./vendor/bin/sail test --filter='GenerateAIProposalJobTest|NewClassTest|AIProposalEndpointsTest|CreationJourneyTest'` → PASS, with no edits to the existing tests.
- [ ] **Step 5: Commit** `refactor(ai): generate proposals through the AI client`.

---

### Task 5: `InterpretReportDocument` uses `AiClient`

**Files:**
- Modify: `api/app/Jobs/InterpretReportDocument.php` (remove `ENDPOINT`, `ANTHROPIC_VERSION` and the `Http` block; keep `CONNECT_TIMEOUT_SECONDS`, `HTTP_TIMEOUT_SECONDS`, `MAX_TOKENS`, `$tries = 1`, `$timeout = 80`)
- Test: `api/tests/Feature/ReportDocumentTest.php` (add tests; existing ones must pass unchanged)

**Interfaces:**
- Consumes: `AiClient::send(AiCall): AiCallResult` (Task 2), recording (Task 3).

Mapping (keep every message string exactly):
- Resolve the client with `app(AiClient::class)` inside `handle()` (the signature has no injected params today; either is fine, injection preferred).
- Call: `new AiCall(feature: 'report_interpretation', system: systemPrompt(), userMessage: userPrompt($pages, $subjects), maxTokens: self::MAX_TOKENS, timeoutSeconds: self::HTTP_TIMEOUT_SECONDS, attempts: 1, connectTimeoutSeconds: self::CONNECT_TIMEOUT_SECONDS, subject: $report)`. **No retry: a retry would send the report text again.**
- `Unreachable` → `'Could not reach the AI provider.'`; `HttpError` → `"AI provider returned HTTP {$status}."`; `Ok` → `parse($result->text, ...)` as today.
- The identity check (`ReportAnonymizer::...->leaksIdentity`) stays before the call, unchanged.

- [ ] **Step 1: Write the failing tests** (append to `ReportDocumentTest.php`, reusing its helpers for a confirmed report in `Interpreting`):
  - `it('interprets through bedrock when bedrock is the provider')`: bedrock config; fake bedrock 200 with a valid proposals JSON (copy the fixture of the existing happy-path test) → report `Proposed`; nothing sent to `api.anthropic.com`.
  - `it('sends a report only once when bedrock fails')`: bedrock fake 503 counting calls → 1 call, report `Error` with `'AI provider returned HTTP 503.'`.
  - `it('leaves a usage record for the report')`: one `AiUsageRecord` with `feature` `report_interpretation` and `subject_id` = report id.
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=ReportDocumentTest` → new bedrock tests FAIL.
- [ ] **Step 3: Implement** the swap.
- [ ] **Step 4: Run** `./vendor/bin/sail test --filter=ReportDocumentTest` → PASS, with no edits to the existing tests.
- [ ] **Step 5: Commit** `refactor(ai): interpret reports through the AI client`.

---

### Task 6: Commands to check the provider and read usage

**Files:**
- Create: `api/app/Console/Commands/AiCheck.php` (`app:ai-check`)
- Create: `api/app/Console/Commands/AiUsage.php` (`app:ai-usage {--days=7}`)
- Test: `api/tests/Feature/AiCommandsTest.php`

**Interfaces:**
- Consumes: `AiProvider` (Task 1), `AiClient`, `AiCall` (Task 2), `AiUsageRecord`, `AiPricing` (Task 3).

Behavior:
- `app:ai-check`: if not configured → error line `AI provider is not configured.` and exit `FAILURE`, no HTTP call. Otherwise one call with `feature: 'check'`, no subject, `maxTokens: 20`, `timeoutSeconds: 30`, system `'Answer with one word.'`, user `'Say OK.'` (fixed fictitious text, never school data). Prints provider, model, outcome, HTTP status, latency ms, input/output tokens and `AiPricing` cost (`—` when the model has no price). Exit `SUCCESS` only on `Ok`. Never prints the key.
- `app:ai-usage`: across all schools (`withoutGlobalScopes()`), records of the last `--days` days grouped by `provider`, `model`, `feature`: calls, errors (outcome ≠ ok), input tokens, output tokens, total estimated cost (USD, 4 decimals), average latency ms. Printed with `$this->table()`; "No AI calls in the last N days." when empty.

- [ ] **Step 1: Write the failing tests** in `AiCommandsTest.php`:
  - `it('checks the configured provider')`: anthropic fake 200 with usage 10/2 → `artisan('app:ai-check')` exits 0 and output contains `anthropic`, `test-model` and `ok`.
  - `it('fails the check when the provider answers an error')`: fake 403 → exit 1, output contains `403`.
  - `it('fails the check without calling when not configured')`: provider `'bedrok'` → exit 1, `Http::assertNothingSent()`.
  - `it('never prints the key')`: bedrock key `'KEY-MARK'`, fake 200 → output does not contain `KEY-MARK`.
  - `it('summarises usage per model and feature')`: create 3 records (2 `proposal.class_session` ok with tokens 1000/200 each on a Sonnet id, 1 `report_interpretation` http_error) and 1 record 10 days old → `artisan('app:ai-usage', ['--days' => 7])` output contains `proposal.class_session` with calls `2`, `report_interpretation` with errors `1`, and not the old record's feature (give it a distinct feature, e.g. `proposal.unit`).
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=AiCommandsTest` → FAIL.
- [ ] **Step 3: Implement** both commands.
- [ ] **Step 4: Run** `./vendor/bin/sail test --filter=AiCommandsTest` → PASS.
- [ ] **Step 5: Commit** `feat(ai): add commands to check the provider and read usage`.

---

### Task 7: Full verification and draft PR

- [ ] **Step 1:** `./vendor/bin/sail bin pint --test` → no changes needed.
- [ ] **Step 2:** `./vendor/bin/sail test` → all green. Compare with the count on `develop` before starting: only new tests added, none removed or skipped.
- [ ] **Step 3:** `git diff --name-only origin/develop...HEAD` → no file from the Global Constraints "do not modify" list.
- [ ] **Step 4:** `git grep -n "api.anthropic.com" app/` → only `app/Services/AI/AiClient.php`.
- [ ] **Step 5:** Push and open the PR **as draft** to `develop`, title `IA: proveedor configurable (Anthropic o Bedrock UE) y registro de uso`. Body: what changed in 5 lines, the new env vars, the rollout checklist below, and the ClickUp task link if Eitán created one. No security findings in the PR body (the repo is public); those go to ClickUp.

---

## Rollout on staging (manual — Pipe)

1. In AWS, region **eu-west-1 (Irlanda)**: confirm access to Claude Haiku 5.5 and Sonnet 5.5, and copy the exact EU inference profile ids.
2. Create a Bedrock API key for staging only, with `bedrock:CallWithBearerToken` and `bedrock:InvokeModel` on those profiles. Do not paste it in chats, tickets or the repo.
3. Staging env: `AI_PROVIDER=bedrock`, `BEDROCK_API_KEY=…`, `BEDROCK_REGION=eu-west-1`, `BEDROCK_MODEL=<Sonnet EU id>`.
4. Deploy, run `php artisan migrate`, restart the queue workers.
5. Run `php artisan app:ai-check` → must print `ok`. If it prints 403/404, check the model access and the profile id; if 429, the account quota.
6. Generate one class on the test school, then `php artisan app:ai-usage --days=1` → one `proposal.class_session` row with tokens and cost.
7. To compare models, switch `BEDROCK_MODEL` to the Haiku EU id, restart the workers and repeat. `app:ai-usage` separates the rows by model.
8. Rollback: `AI_PROVIDER=anthropic` (the current keys) and restart the workers. No code change.
