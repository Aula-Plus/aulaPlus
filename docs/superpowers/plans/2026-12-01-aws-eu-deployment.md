# AWS Ireland Production Deployment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Run Aula+ in production entirely inside AWS `eu-west-1` (ECS Fargate + RDS + S3 + SES + Bedrock EU), defined as Terraform in `infra/`, deployed from GitHub Actions without any long-lived AWS key.

**Architecture:** `app.aulaplus.com.uy` is CloudFront + private S3 serving only the static SPA. `api.aulaplus.com.uy` is a public ALB in Ireland in front of an ECS `web` service; an ECS `worker` service runs `queue:work` + `schedule:work`; a `migrate` task definition runs once per deploy. RDS PostgreSQL sits in isolated subnets. Every AWS call from the app uses the ECS task role. Spec: `docs/superpowers/specs/2026-12-01-aws-eu-deployment-design.md`.

**Tech Stack:** Laravel 13 / PHP 8.3 / Pest, AWS SDK for PHP 3 (SigV4), Docker (`serversideup/php:8.3.36-fpm-nginx`, linux/arm64), Terraform ≥ 1.10 + AWS provider `~> 6.0` + random `~> 3.6`, GitHub Actions (OIDC).

## Global Constraints

- Region `eu-west-1` for every regional resource. The only exception is the CloudFront certificate, which ACM must issue in `us-east-1`.
- Bedrock: EU inference profiles only (`eu.` prefix). IAM allows only `arn:aws:bedrock:eu-*::foundation-model/anthropic.*` and `eu.anthropic.*` profiles.
- No long-lived AWS keys anywhere: not in the app env, not in GitHub, not on laptops. The owner works locally through SSO.
- Never log secrets, tokens, prompts or student data (CLAUDE.md rules 2 and 11).
- All code, identifiers and comments in English. User-facing text in Spanish.
- Backend: `./vendor/bin/sail bin pint` + `./vendor/bin/sail test` before each backend commit (run from `api/`).
- Terraform: `terraform fmt -recursive infra` + `validate` before each infra commit.
- Feature branch `feature/aws-migration`, cut from `develop`; PR to `develop`; `develop` → `main` triggers the production deploy.
- Names: resource prefix `aulaplus-prod`, SSM prefix `/aulaplus/prod/`, domain `aulaplus.com.uy`, GitHub repo `Aula-Plus/aulaPlus`.
- Terraform without a local install: define this shell helper once per shell, from the repo root.

  ```bash
  tf() { dir="$1"; shift; docker run --rm -v "$PWD/infra:/infra" -w "/infra/$dir" hashicorp/terraform:latest "$@"; }
  ```

  Usage: `tf envs/prod validate`. It is for `fmt`, `init -backend=false` and `validate` only, so it needs no AWS credentials. Part C (`plan`/`apply`) uses the owner's native install, `terraform -chdir=infra/<dir> …`.

---

## Task order and dependencies

- **Part A (app, Tasks 1–4).** Needs no AWS account and can start now.
- **Part B (Terraform + CI, Tasks 5–12).** Can be written and `validate`d without an account.
- **Part C (go-live, Tasks 13–15).** Needs the owner prerequisites in Task 0.
- **Task 0** is done by the owner in parallel with Parts A and B.

---

### Task 0: Owner prerequisites (human only — Claude cannot do these)

**Files:** none.

- [ ] **Step 1: Register the domain.** Buy `aulaplus.com.uy` at NIC Uruguay (https://nic.uy). Do not configure DNS yet: Task 13 produces the Route 53 name servers to delegate to.
- [ ] **Step 2: Create the AWS account.**
  1. Sign up at aws.amazon.com with a project email (not a personal one if avoidable).
  2. Enable MFA on the root user.
  3. Billing → Credits → redeem the US$5,000 code. Note its **expiry date** and its **eligible services**: confirm whether Amazon Bedrock third-party models (Anthropic) are covered.
- [ ] **Step 3: Create a daily-use admin.** IAM Identity Center, region `eu-west-1`:
  1. Enable it.
  2. Create a user and assign `AdministratorAccess` on the account.
  3. Stop using root.
- [ ] **Step 4: Set up local tools.**

  ```bash
  brew install awscli session-manager-plugin jq hashicorp/tap/terraform
  aws configure sso   # profile name: aulaplus, region eu-west-1
  aws sso login --profile aulaplus
  export AWS_PROFILE=aulaplus
  aws sts get-caller-identity
  ```

  Expected: JSON with the account id. Write the account id down; Task 13 needs it.
- [ ] **Step 5: Enable Bedrock models.** Bedrock console in `eu-west-1` → Model access → request access to Anthropic Claude Haiku 5.5 and Sonnet 5.5 (fill in the use-case form).
- [ ] **Step 6: Install the GitHub CLI.** `brew install gh`, then `gh auth login` with an account that is an admin of `Aula-Plus/aulaPlus`.

---

## Part A — Application changes

### Task 1: Trust the load balancer's forwarded headers

Without this, every request appears to come from the ALB's private IP. The `login` limiter (6/min by IP) and the guest `api` limiter (60/min) then become shared by all users, and the scheme is seen as `http`.

**Files:**
- Modify: `api/config/app.php` (add `trusted_proxies` after `frontend_url`, line 57)
- Modify: `api/app/Providers/AppServiceProvider.php` (`boot()`)
- Modify: `api/phpunit.xml` (add `TRUSTED_PROXIES` env)
- Create: `api/tests/Feature/TrustedProxiesTest.php`

**Interfaces:**
- Produces: config key `app.trusted_proxies` (env `TRUSTED_PROXIES`, comma-separated IPs/CIDRs, empty = trust none). Task 9 sets `TRUSTED_PROXIES` to the VPC CIDR.

- [ ] **Step 1: Write the failing test.** Create `api/tests/Feature/TrustedProxiesTest.php`:

```php
<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Production sits behind an ALB inside the VPC (TRUSTED_PROXIES = VPC CIDR;
 * phpunit.xml sets 10.0.0.0/16). The client IP must be the one the balancer
 * forwards, or every rate limit keyed by IP becomes global.
 */
function viaBalancer(string $clientIp)
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
        ->withHeaders(['X-Forwarded-For' => $clientIp, 'Referer' => config('app.url')]);
}

beforeEach(function () {
    Route::get('/_test/client-ip', fn (Request $request) => $request->ip());
});

it('takes the client ip forwarded by a proxy inside the vpc', function () {
    viaBalancer('203.0.113.7')->get('/_test/client-ip')->assertSeeText('203.0.113.7');
});

it('ignores a spoofed x-forwarded-for added by the client', function () {
    // The ALB appends the address it saw: "<spoofed>, <real>".
    viaBalancer('1.2.3.4, 203.0.113.7')->get('/_test/client-ip')->assertSeeText('203.0.113.7');
});

it('ignores forwarded headers from outside the vpc', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
        ->withHeader('X-Forwarded-For', '203.0.113.7')
        ->get('/_test/client-ip')
        ->assertSeeText('198.51.100.1');
});

it('throttles logins per client, not per balancer', function () {
    config(['auth.login_max_attempts' => 2]);
    $credentials = ['email' => 'nobody@escuela.test', 'password' => 'wrong'];

    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(422);
    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(422);
    viaBalancer('203.0.113.7')->postJson('/api/login', $credentials)->assertStatus(429);

    // Another teacher behind the same balancer is not blocked.
    viaBalancer('198.51.100.9')->postJson('/api/login', $credentials)->assertStatus(422);
});
```

- [ ] **Step 2: Run it and confirm it fails.**

Run (from `api/`): `./vendor/bin/sail test --filter=TrustedProxiesTest`
Expected: 3 failures. The first two see `10.0.1.5`; the throttle test gets `429` for the second client. The "outside the vpc" test already passes.

- [ ] **Step 3: Add the config key.** In `api/config/app.php`, right after the `'frontend_url' => …` line:

```php
    /*
    | Load balancers whose X-Forwarded-* headers are trusted: comma-separated
    | IPs or CIDRs. Production sets the VPC CIDR (only the ALB lives there and
    | reaches the app), so the real client IP drives every IP rate limit.
    | Empty trusts no proxy.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),
```

- [ ] **Step 4: Apply it at boot.** In `api/app/Providers/AppServiceProvider.php`:
  1. Add `use Illuminate\Http\Middleware\TrustProxies;` to the imports.
  2. Add this as the first statement of `boot()`:

```php
        $trustedProxies = array_filter(array_map('trim', explode(',', (string) config('app.trusted_proxies'))));
        if ($trustedProxies !== []) {
            TrustProxies::at($trustedProxies);
        }
```

- [ ] **Step 5: Set the test env.** In `api/phpunit.xml`, next to the other `<env>` lines:

```xml
        <env name="TRUSTED_PROXIES" value="10.0.0.0/16"/>
```

- [ ] **Step 6: Run the tests.**

Run: `./vendor/bin/sail test --filter=TrustedProxiesTest` → 4 passed.
Then: `./vendor/bin/sail test` → whole suite green. Per the project's local-testing notes, the 8 `SupportMessageTest` failures that only happen locally are pre-existing.

- [ ] **Step 7: Format and commit.**

```bash
./vendor/bin/sail bin pint
git add api/config/app.php api/app/Providers/AppServiceProvider.php api/phpunit.xml api/tests/Feature/TrustedProxiesTest.php
git commit -m "API: confiar en el balanceador para la IP real del cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Bedrock through the IAM role (SigV4)

**Files:**
- Modify: `api/composer.json` / `api/composer.lock` (make `aws/aws-sdk-php` a direct dependency; already locked at 3.400.1 through flysystem)
- Modify: `api/config/services.php` (`bedrock.auth`)
- Modify: `api/app/Support/AiProvider.php`
- Create: `api/app/Services/AI/BedrockRequestSigner.php`
- Modify: `api/app/Services/AI/AiClient.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (`register()`)
- Test: `api/tests/Feature/AiProviderTest.php`, `api/tests/Feature/AiClientTest.php`

**Interfaces:**
- Produces:
  - `AiProvider::AUTH_API_KEY = 'api_key'`, `AiProvider::AUTH_IAM = 'iam'`, `AiProvider::bedrockAuth(): string`.
  - `App\Services\AI\BedrockRequestSigner::__construct(\Closure $credentials)`, where the closure returns a promise of `Aws\Credentials\CredentialsInterface`.
  - `BedrockRequestSigner::sign(RequestInterface $request, string $region): RequestInterface`.
  - Env `BEDROCK_AUTH` (`api_key` default | `iam`). Task 9 sets `iam`.

- [ ] **Step 1: Declare the SDK dependency.**

Run (from `api/`): `./vendor/bin/sail composer require aws/aws-sdk-php:^3.400`
Expected: `composer.json` gains `"aws/aws-sdk-php": "^3.400"`. The lock keeps 3.400.x, or moves to a newer 3.x patch.

- [ ] **Step 2: Write the failing provider tests.** Append to `api/tests/Feature/AiProviderTest.php`:

```php
it('is configured for bedrock through the task role without an api key', function () {
    bedrockConfig(['services.bedrock.auth' => 'iam', 'services.bedrock.api_key' => null]);

    expect(AiProvider::isConfigured())->toBeTrue()
        ->and(AiProvider::bedrockAuth())->toBe('iam');
});

it('still enforces the EU region and profile with the task role', function (array $overrides) {
    bedrockConfig(['services.bedrock.auth' => 'iam', 'services.bedrock.api_key' => null, ...$overrides]);

    expect(AiProvider::isConfigured())->toBeFalse();
})->with([
    'us region' => [['services.bedrock.region' => 'us-east-1']],
    'us profile' => [['services.bedrock.model' => 'us.anthropic.claude-sonnet-5-5']],
]);

it('is not configured for an unknown bedrock auth mode', function () {
    bedrockConfig(['services.bedrock.auth' => 'iAm']);

    expect(AiProvider::isConfigured())->toBeFalse();
});
```

- [ ] **Step 3: Write the failing client tests.** In `api/tests/Feature/AiClientTest.php`:
  1. Add these imports: `use App\Services\AI\BedrockRequestSigner;`, `use Aws\Credentials\CredentialProvider;`, `use Aws\Credentials\Credentials;`, `use Aws\Exception\CredentialsException;`, `use GuzzleHttp\Promise\Create;`.
  2. Append:

```php
function useBedrockRole(?Closure $credentials = null): void
{
    config([
        'services.ai.provider' => 'bedrock',
        'services.bedrock.auth' => 'iam',
        'services.bedrock.api_key' => null,
        'services.bedrock.region' => 'eu-west-1',
        'services.bedrock.model' => 'eu.anthropic.claude-sonnet-5-5',
    ]);
    app()->instance(BedrockRequestSigner::class, new BedrockRequestSigner(
        $credentials ?? CredentialProvider::fromCredentials(new Credentials('AKIDEXAMPLE', 'test-secret', 'test-session-token')),
    ));
}

it('signs the bedrock request with sigv4 when using the task role', function () {
    useBedrockRole();
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(messagesReply(), 200)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->ok())->toBeTrue()->and($result->provider)->toBe('bedrock');

    Http::assertSent(function (Request $request) {
        $authorization = $request->header('Authorization')[0] ?? '';

        return $request->url() === 'https://bedrock-runtime.eu-west-1.amazonaws.com/model/eu.anthropic.claude-sonnet-5-5/invoke'
            && str_starts_with($authorization, 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/')
            && str_contains($authorization, '/eu-west-1/bedrock/aws4_request')
            && $request->hasHeader('X-Amz-Date')
            && $request->hasHeader('X-Amz-Security-Token', 'test-session-token')
            && $request['anthropic_version'] === 'bedrock-2023-05-31';
    });
});

it('never puts the role credentials in the result', function () {
    useBedrockRole();
    Http::fake(['bedrock-runtime.eu-west-1.amazonaws.com/*' => Http::response(['message' => 'denied'], 403)]);

    $result = app(AiClient::class)->send(clientCall());

    expect($result->httpStatus)->toBe(403)
        ->and(str_contains(serialize($result), 'test-secret'))->toBeFalse()
        ->and(str_contains(serialize($result), 'test-session-token'))->toBeFalse();
});

it('reports unreachable when the role credentials cannot be loaded', function () {
    useBedrockRole(fn () => Create::rejectionFor(new CredentialsException('no credentials')));
    Http::fake();

    $result = app(AiClient::class)->send(clientCall());

    expect($result->outcome)->toBe(AiCallOutcome::Unreachable)
        ->and($result->text)->toBeNull();
    Http::assertNothingSent();
});
```

- [ ] **Step 4: Run them and confirm they fail.**

Run: `./vendor/bin/sail test --filter='AiProviderTest|AiClientTest'`
Expected: the new tests fail. There is no `bedrockAuth()` method, the `BedrockRequestSigner` class does not exist, and with no key the provider is "not configured".

- [ ] **Step 5: Add the config key.** In `api/config/services.php`, inside the `'bedrock' => [` array, before `'api_key'`:

```php
        // How requests are authenticated: 'api_key' (bearer Bedrock API key,
        // local development) or 'iam' (SigV4 with the environment's AWS
        // credentials — the ECS task role in production, no stored key).
        'auth' => env('BEDROCK_AUTH', 'api_key'),
```

- [ ] **Step 6: Teach `AiProvider` the auth mode.** In `api/app/Support/AiProvider.php`:
  1. Add the constants after `BEDROCK`:

```php
    public const AUTH_API_KEY = 'api_key';

    public const AUTH_IAM = 'iam';
```

  2. Add this method after `model()`:

```php
    /** How Bedrock requests are authenticated (`BEDROCK_AUTH`). */
    public static function bedrockAuth(): string
    {
        return (string) config('services.bedrock.auth', self::AUTH_API_KEY);
    }
```

  3. In `isConfigured()`, replace the bedrock arm:

```php
            self::BEDROCK => self::hasBedrockCredentials()
                && self::isEuRegion(config('services.bedrock.region'))
                && self::isEuProfile(self::model()),
```

  4. Add this private method before `isEuProfile()`:

```php
    /**
     * An API key must be present in `api_key` mode; in `iam` mode the AWS SDK
     * finds the role's credentials at call time. Any other mode is a typo and
     * means "not configured".
     */
    private static function hasBedrockCredentials(): bool
    {
        return match (self::bedrockAuth()) {
            self::AUTH_API_KEY => filled(config('services.bedrock.api_key')),
            self::AUTH_IAM => true,
            default => false,
        };
    }
```

- [ ] **Step 7: Create the signer.** `api/app/Services/AI/BedrockRequestSigner.php`:

```php
<?php

namespace App\Services\AI;

use Aws\Credentials\CredentialsInterface;
use Aws\Signature\SignatureV4;
use Closure;
use Psr\Http\Message\RequestInterface;

/**
 * Signs Bedrock Runtime requests with AWS Signature V4 using the environment's
 * credentials (the ECS task role in production), so no Bedrock key is stored
 * anywhere. The credential provider is the AWS SDK's; memoized, it refreshes
 * the role's temporary credentials before they expire. Credentials are never
 * logged nor kept beyond the signature.
 */
final class BedrockRequestSigner
{
    /** Bedrock Runtime's SigV4 signing name. */
    private const SERVICE = 'bedrock';

    /**
     * @param  Closure(): \GuzzleHttp\Promise\PromiseInterface  $credentials  an AWS SDK credential provider
     */
    public function __construct(private readonly Closure $credentials) {}

    public function sign(RequestInterface $request, string $region): RequestInterface
    {
        /** @var CredentialsInterface $credentials */
        $credentials = ($this->credentials)()->wait();

        return (new SignatureV4(self::SERVICE, $region))->signRequest($request, $credentials);
    }
}
```

- [ ] **Step 8: Register it.** In `api/app/Providers/AppServiceProvider.php`:
  1. Add the imports `use App\Services\AI\BedrockRequestSigner;` and `use Aws\Credentials\CredentialProvider;`.
  2. At the end of `register()`:

```php
        // Bedrock with BEDROCK_AUTH=iam: the SDK's default chain resolves the
        // ECS task role (or a local AWS profile), memoized and auto-refreshed.
        $this->app->singleton(BedrockRequestSigner::class, fn () => new BedrockRequestSigner(
            CredentialProvider::memoize(CredentialProvider::defaultProvider()),
        ));
```

- [ ] **Step 9: Use it in `AiClient`.** In `api/app/Services/AI/AiClient.php`:
  1. Add the imports `use Aws\Exception\CredentialsException;` and `use Psr\Http\Message\RequestInterface;`.
  2. Replace the class docblock paragraph "Bedrock is reached with plain HTTP and a Bedrock API key (bearer token): …" with:

```php
 * Bedrock is reached with plain HTTP, authenticated either by a Bedrock API
 * key (bearer token, `BEDROCK_AUTH=api_key`) or by SigV4 with the
 * environment's AWS role (`BEDROCK_AUTH=iam`, production): same Messages body
 * without `model` and with Bedrock's `anthropic_version`; the response has the
 * same shape as Anthropic's.
```

  3. In `send()`, in the bedrock branch of the `[$request, $url, $body]` ternary, replace

```php
                Http::withToken((string) config('services.bedrock.api_key'))
                    ->withHeaders(['content-type' => 'application/json', 'accept' => 'application/json']),
```

  with

```php
                $this->bedrockRequest(),
```

  4. Change the catch to:

```php
        } catch (ConnectionException|CredentialsException) {
```

  5. Add this private method after `send()`:

```php
    /**
     * The Bedrock request, authenticated per `BEDROCK_AUTH`. With the role,
     * the signature is computed at send time over the final body, so each
     * retry is signed afresh.
     */
    private function bedrockRequest(): PendingRequest
    {
        $request = Http::withHeaders(['content-type' => 'application/json', 'accept' => 'application/json']);

        if (AiProvider::bedrockAuth() === AiProvider::AUTH_IAM) {
            $region = (string) config('services.bedrock.region');

            return $request->withRequestMiddleware(
                fn (RequestInterface $outgoing) => app(BedrockRequestSigner::class)->sign($outgoing, $region),
            );
        }

        return $request->withToken((string) config('services.bedrock.api_key'));
    }
```

- [ ] **Step 10: Document the env var.** In `api/.env.example`, after `BEDROCK_API_KEY=`:

```dotenv
# How Bedrock requests are authenticated: api_key (BEDROCK_API_KEY above, local
# development) or iam (the environment's AWS role — production on ECS; no key).
BEDROCK_AUTH=api_key
```

- [ ] **Step 11: Run the tests.**

Run: `./vendor/bin/sail test --filter='AiProviderTest|AiClientTest'` → all pass, old and new.
Then: `./vendor/bin/sail test` → green, except the known local-only `SupportMessageTest` failures.
If the SigV4 assertion fails because `X-Amz-Security-Token` is missing, print the headers with `dump($request->headers())` inside the closure and adjust the assertion. `SignatureV4::signRequest` only adds that header when the credentials carry a token. Do not drop the `Authorization` prefix check.

- [ ] **Step 12: Format and commit.**

```bash
./vendor/bin/sail bin pint
git add api/composer.json api/composer.lock api/config/services.php api/app/Support/AiProvider.php api/app/Services/AI/BedrockRequestSigner.php api/app/Services/AI/AiClient.php api/app/Providers/AppServiceProvider.php api/.env.example api/tests/Feature/AiProviderTest.php api/tests/Feature/AiClientTest.php
git commit -m "IA: Bedrock con el rol IAM (SigV4), sin clave guardada

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

- [ ] **Step 13: Tell the AI track.** Add a comment to the ClickUp task of the model-testing / Laravel AI SDK work saying that `BEDROCK_AUTH=iam` exists, so a migration to the SDK keeps role-based auth. Check the ClickUp call budget first (about 100 calls a day).

---

### Task 3: Production container image

**Files:**
- Modify: `api/Dockerfile`
- Modify: `api/.dockerignore`

**Interfaces:**
- Produces: an image whose boot never migrates. Task 9 runs it with three commands: the default (web), `php artisan queue:work …` / `php artisan schedule:work` (worker), and `sh -c "php artisan migrate --force && php artisan db:seed --force"` (migrate).

- [ ] **Step 1: Replace the env block of `api/Dockerfile`.** Replace everything from `# Runs migrations on boot, …` to the end of the `ENV` block with:

```dockerfile
# Starts php-fpm + nginx via the base image's s6 supervisor. AUTORUN keeps the
# Laravel caches (config/route/view/event) warm on boot but never migrates:
# web and worker containers start together and would race. Migrations run as a
# one-off ECS task in each deploy (.github/workflows/deploy.yml).
# Upload ceiling above the app's largest rule (materials: 20 MB).
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=false \
    AUTORUN_LARAVEL_STORAGE_LINK=false \
    PHP_OPCACHE_ENABLE=1 \
    PHP_UPLOAD_MAX_FILE_SIZE=25M \
    PHP_POST_MAX_SIZE=25M \
    SSL_MODE=off
```

  Keep `EXPOSE 8080`.

- [ ] **Step 2: Keep local build leftovers out of the image.** Append to `api/.dockerignore`:

```
storage/logs/*.log
storage/framework/views/*.php
bootstrap/cache/*.php
```

- [ ] **Step 3: Build for ARM and check the limits.** From the repo root:

```bash
docker build --platform linux/arm64 -t aulaplus-api:local api/
docker run --rm --platform linux/arm64 --entrypoint php aulaplus-api:local -r 'echo ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), PHP_EOL;'
docker run --rm --platform linux/arm64 --entrypoint sh aulaplus-api:local -c 'grep -rn "client_max_body_size" /etc/nginx/ || true'
```

Expected: `25M 25M`, and an nginx `client_max_body_size` of at least 25M (or one derived from `PHP_POST_MAX_SIZE`). If nginx shows a smaller fixed value, look up the image's variable for it in the serversideup environment-variable reference and add it to the `ENV` block with `25M`. Then rebuild and re-check.

- [ ] **Step 4: Check that boot does not migrate.**

```bash
docker run --rm --platform linux/arm64 -e APP_KEY=base64:$(openssl rand -base64 32) -e DB_CONNECTION=sqlite -e DB_DATABASE=/tmp/x.sqlite -e SESSION_DRIVER=array -e CACHE_STORE=array -e LOG_CHANNEL=stderr -p 8080:8080 --name api-smoke -d aulaplus-api:local
sleep 15; curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/up; docker logs api-smoke 2>&1 | grep -i migrat || echo "no migration on boot"; docker rm -f api-smoke
```

Expected: `200` and `no migration on boot`.

- [ ] **Step 5: Commit.**

```bash
git add api/Dockerfile api/.dockerignore
git commit -m "Docker: migraciones fuera del arranque y límite de subida explícito

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Production environment documentation

**Files:**
- Modify: `api/.env.example` (database comment, S3 block, new production block)
- Modify: `README.md` ("Deployment (later)" section)
- Modify: `docs/ARCHITECTURE.md` (stack table rows "Base de datos", "Storage", "IA (futuro)", "Hosting"; line ~508 "Storage R2")

- [ ] **Step 1: Update `api/.env.example`.**
  1. Replace the DB comment `# Defaults match the Sail "pgsql" service. In production these come from the managed provider (Railway/Render/Neon) — never hardcode real hosts here.` with:

```dotenv
# Defaults match the Sail "pgsql" service. In production these come from RDS
# via the ECS task definition (infra/) — never hardcode real hosts here.
# Production also sets DB_SSLMODE=require.
```

  2. Replace the S3 block header and values (`# --- Private file storage (S3-compatible, e.g. Cloudflare R2) ---` through `AWS_USE_PATH_STYLE_ENDPOINT=true`) with:

```dotenv
# --- Private file storage (Amazon S3, eu-west-1) ---
# Buckets MUST be private; files are served via temporary signed URLs only.
# Production leaves the key and secret EMPTY: the SDK uses the ECS task role.
# Set them only to reach a bucket from a laptop (never commit them).
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=eu-west-1
AWS_BUCKET=
AWS_ENDPOINT=
AWS_USE_PATH_STYLE_ENDPOINT=false
```

  3. Append at the end of the file:

```dotenv
# --- Production (AWS eu-west-1) ---
# Set by the ECS task definitions in infra/modules/backend; listed here so the
# contract is visible. Do not copy these into a local .env.
# APP_ENV=production
# APP_DEBUG=false
# APP_URL=https://api.aulaplus.com.uy
# FRONTEND_URL=https://app.aulaplus.com.uy
# SANCTUM_STATEFUL_DOMAINS=app.aulaplus.com.uy
# SESSION_DOMAIN=.aulaplus.com.uy
# SESSION_SECURE_COOKIE=true
# LOG_CHANNEL=stderr
# LOG_LEVEL=info
# DB_SSLMODE=require
# MAIL_MAILER=ses
# MAIL_FROM_ADDRESS=no-reply@aulaplus.com.uy
# SYLLABUS_DISK=s3 / REPORT_DISK=s3 / MATERIAL_DISK=s3
# AI_PROVIDER=bedrock / BEDROCK_AUTH=iam / BEDROCK_REGION=eu-west-1
# Load balancers whose X-Forwarded-* headers are trusted (production: VPC CIDR).
TRUSTED_PROXIES=
```

- [ ] **Step 2: Replace the README "Deployment (later)" section** (the three bullets at the end of `README.md`) with:

```markdown
## Deployment

Production runs in AWS `eu-west-1` (Ireland) so personal data stays in the EU
(URCDP-adequate destination). Infrastructure is Terraform in `infra/`
(see `infra/README.md`); the design is in
`docs/superpowers/specs/2026-12-01-aws-eu-deployment-design.md`.

- `app.aulaplus.com.uy` — SPA on CloudFront + private S3 (static files only).
- `api.aulaplus.com.uy` — Laravel on ECS Fargate behind an ALB, RDS PostgreSQL,
  private S3, SES, Bedrock (EU inference profiles).
- Every push to `main` that passes CI deploys through
  `.github/workflows/deploy.yml` (GitHub OIDC, no stored AWS keys).
```

- [ ] **Step 3: Update `docs/ARCHITECTURE.md`.** In the stack table, replace these rows:

```markdown
| Base de datos | PostgreSQL (Amazon RDS en eu-west-1; por env, nunca hardcodeado) |
| Storage | Amazon S3 privado (eu-west-1) — discos privados + URLs firmadas de 5 min; credenciales por rol IAM |
| IA | Claude en Amazon Bedrock con perfiles de inferencia `eu.*` (Jobs + Queues); autenticación por rol IAM en producción |
| Hosting | AWS eu-west-1: front en CloudFront + S3; API en ECS Fargate + ALB; worker y scheduler en ECS; infra en Terraform (`infra/`) |
```

  In the pending-items list, replace the bullet `- Storage R2 + URLs firmadas (config lista en \`.env\`, sin uso todavía).` with `- Sentry (región UE) y Playwright E2E.`, and delete the now-duplicate `- Sentry, Playwright E2E.` bullet.

- [ ] **Step 4: Commit.**

```bash
git add api/.env.example README.md docs/ARCHITECTURE.md
git commit -m "Docs: entorno de producción en AWS Irlanda

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Part B — Infrastructure as code

Final layout:

```
infra/
├── README.md
├── .gitignore
├── bootstrap/            # Terraform state bucket (local state, run once)
├── envs/prod/            # wires the modules; prod.auto.tfvars (gitignored)
├── modules/
│   ├── network/          # VPC, subnets, routes, S3 endpoint, security groups
│   ├── database/         # RDS + DB password in SSM
│   ├── storage/          # private files bucket
│   ├── mail/             # SES domain identity + DNS
│   ├── backend/          # ECR, ECS, ALB, task defs, IAM, logs, APP_KEY
│   ├── frontend/         # SPA bucket, CloudFront, certificate, DNS
│   ├── ci/               # GitHub OIDC + deploy role
│   └── observability/    # CloudTrail, alarms, budget
└── scripts/set-github-vars.sh
```

### Task 5: Infra skeleton, state bucket and CI validation

**Files:**
- Create: `infra/.gitignore`, `infra/README.md`
- Create: `infra/bootstrap/main.tf`
- Create: `infra/envs/prod/versions.tf`, `infra/envs/prod/variables.tf`, `infra/envs/prod/main.tf`, `infra/envs/prod/outputs.tf`, `infra/envs/prod/prod.auto.tfvars.example`
- Modify: `.github/workflows/ci.yml` (add `infra` job)

**Interfaces:**
- Produces:
  - Provider alias `aws.us_east_1` in `envs/prod`.
  - `aws_route53_zone.main` (resource address used by `-target` in Task 13).
  - Locals `local.name = "aulaplus-prod"` and `local.ssm_prefix = "aulaplus/prod"`.
  - Variables `domain`, `github_repository`, `alert_email`, `support_notify_emails`, `bedrock_model`, `running`, `monthly_budget_usd`.

- [ ] **Step 1: `infra/.gitignore`**

```gitignore
.terraform/
*.tfstate
*.tfstate.*
crash.log
*.auto.tfvars
!*.auto.tfvars.example
tfplan
```

- [ ] **Step 2: `infra/bootstrap/main.tf`** (state bucket; local state, run once by the owner)

```hcl
terraform {
  required_version = ">= 1.10"
  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.0"
    }
  }
}

provider "aws" {
  region = "eu-west-1"
  default_tags {
    tags = { Project = "aulaplus", ManagedBy = "terraform", Stack = "bootstrap" }
  }
}

data "aws_caller_identity" "current" {}

resource "aws_s3_bucket" "state" {
  bucket = "aulaplus-tfstate-${data.aws_caller_identity.current.account_id}"
  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_s3_bucket_versioning" "state" {
  bucket = aws_s3_bucket.state.id
  versioning_configuration {
    status = "Enabled"
  }
}

resource "aws_s3_bucket_server_side_encryption_configuration" "state" {
  bucket = aws_s3_bucket.state.id
  rule {
    apply_server_side_encryption_by_default {
      sse_algorithm = "AES256"
    }
  }
}

resource "aws_s3_bucket_public_access_block" "state" {
  bucket                  = aws_s3_bucket.state.id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

data "aws_iam_policy_document" "state" {
  statement {
    sid       = "TlsOnly"
    effect    = "Deny"
    actions   = ["s3:*"]
    resources = [aws_s3_bucket.state.arn, "${aws_s3_bucket.state.arn}/*"]
    principals {
      type        = "*"
      identifiers = ["*"]
    }
    condition {
      test     = "Bool"
      variable = "aws:SecureTransport"
      values   = ["false"]
    }
  }
}

resource "aws_s3_bucket_policy" "state" {
  bucket = aws_s3_bucket.state.id
  policy = data.aws_iam_policy_document.state.json
}

output "state_bucket" {
  value = aws_s3_bucket.state.bucket
}
```

- [ ] **Step 3: `infra/envs/prod/versions.tf`**

```hcl
terraform {
  required_version = ">= 1.10"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.0"
    }
    random = {
      source  = "hashicorp/random"
      version = "~> 3.6"
    }
  }

  # Bucket passed at init: -backend-config="bucket=aulaplus-tfstate-<ACCOUNT_ID>"
  backend "s3" {
    key          = "prod/terraform.tfstate"
    region       = "eu-west-1"
    encrypt      = true
    use_lockfile = true
  }
}

provider "aws" {
  region = "eu-west-1"
  default_tags {
    tags = { Project = "aulaplus", Environment = "prod", ManagedBy = "terraform" }
  }
}

# CloudFront only accepts ACM certificates from us-east-1. Nothing else runs there.
provider "aws" {
  alias  = "us_east_1"
  region = "us-east-1"
  default_tags {
    tags = { Project = "aulaplus", Environment = "prod", ManagedBy = "terraform" }
  }
}
```

- [ ] **Step 4: `infra/envs/prod/variables.tf`**

```hcl
variable "domain" {
  type    = string
  default = "aulaplus.com.uy"
}

variable "github_repository" {
  type    = string
  default = "Aula-Plus/aulaPlus"
}

variable "alert_email" {
  description = "Receives alarms and budget alerts (set in prod.auto.tfvars, not committed)."
  type        = string
}

variable "support_notify_emails" {
  description = "Comma-separated emails for «Ayuda y sugerencias» (SUPPORT_NOTIFY_EMAILS)."
  type        = string
  default     = ""
}

variable "bedrock_model" {
  description = "EU inference profile id (eu.*). Empty keeps AI features off (503)."
  type        = string
  default     = ""
}

variable "running" {
  description = "false = services exist with 0 tasks (before the first image is pushed)."
  type        = bool
  default     = false
}

variable "monthly_budget_usd" {
  type    = number
  default = 150
}
```

- [ ] **Step 5: `infra/envs/prod/main.tf`** (Task 5 version: zone only; later tasks append module blocks)

```hcl
locals {
  name       = "aulaplus-prod"
  ssm_prefix = "aulaplus/prod"
  app_domain = "app.${var.domain}"
  api_domain = "api.${var.domain}"
}

resource "aws_route53_zone" "main" {
  name = var.domain
}
```

- [ ] **Step 6: `infra/envs/prod/outputs.tf`**

```hcl
output "name_servers" {
  description = "Delegate the domain to these at NIC Uruguay."
  value       = aws_route53_zone.main.name_servers
}
```

- [ ] **Step 7: `infra/envs/prod/prod.auto.tfvars.example`**

```hcl
# Copy to prod.auto.tfvars (gitignored) and fill in.
alert_email           = "alertas@example.com"
support_notify_emails = ""
bedrock_model         = ""
running               = false
monthly_budget_usd    = 150
```

- [ ] **Step 8: `infra/README.md`**

````markdown
# Aula+ infrastructure (AWS eu-west-1)

Design: `docs/superpowers/specs/2026-12-01-aws-eu-deployment-design.md`.
Rollout steps: `docs/superpowers/plans/2026-12-01-aws-eu-deployment.md` (Part C).

Everything runs in `eu-west-1` (Ireland). The only exception is the CloudFront
certificate, which ACM requires in `us-east-1`.

## Day to day

```bash
export AWS_PROFILE=aulaplus && aws sso login
cd infra/envs/prod
terraform init -backend-config="bucket=aulaplus-tfstate-<ACCOUNT_ID>"
terraform plan -out tfplan    # paste the summary into the PR
terraform apply tfplan
```

- Terraform owns task definitions (env vars, secrets, sizes). CI only swaps the
  image. After changing env vars here, run the Deploy workflow
  (`gh workflow run deploy.yml --ref main`) so the running tasks pick them up.
- Secrets live in SSM Parameter Store under `/aulaplus/prod/`. Never put a
  secret in `*.tf` or in GitHub.
- First user (interactive, through ECS Exec):
  `aws ecs execute-command --cluster aulaplus-prod --task <web task id> --container web --interactive --command "php artisan app:create-user"`.
````

- [ ] **Step 9: Add the CI job.** Append to `.github/workflows/ci.yml` under `jobs:`:

```yaml
  infra:
    name: Infra · Terraform (fmt + validate)
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7

      - name: Setup Terraform
        uses: hashicorp/setup-terraform@v3

      - name: Format
        run: terraform fmt -check -recursive infra

      - name: Validate bootstrap
        run: terraform -chdir=infra/bootstrap init -backend=false -input=false && terraform -chdir=infra/bootstrap validate

      - name: Validate prod
        run: terraform -chdir=infra/envs/prod init -backend=false -input=false && terraform -chdir=infra/envs/prod validate
```

- [ ] **Step 10: Validate locally.**

```bash
tf . fmt -recursive
tf bootstrap init -backend=false && tf bootstrap validate
tf envs/prod init -backend=false && tf envs/prod validate
```

Expected: `Success! The configuration is valid.` twice. `init` creates `.terraform.lock.hcl` files; commit them.

- [ ] **Step 11: Commit.**

```bash
git add infra .github/workflows/ci.yml
git commit -m "Infra: esqueleto de Terraform, bucket de estado y validación en CI

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Network module

**Files:**
- Create: `infra/modules/network/main.tf`, `variables.tf`, `outputs.tf`
- Modify: `infra/envs/prod/main.tf` (append module), `infra/envs/prod/outputs.tf`

**Interfaces:**
- Produces outputs `vpc_id`, `vpc_cidr`, `public_subnet_ids`, `private_subnet_ids`, `alb_security_group_id`, `app_security_group_id`, `db_security_group_id`.

- [ ] **Step 1: `infra/modules/network/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "cidr" {
  type    = string
  default = "10.0.0.0/16"
}
```

- [ ] **Step 2: `infra/modules/network/main.tf`**

```hcl
data "aws_availability_zones" "available" {
  state = "available"
}

data "aws_region" "current" {}

locals {
  azs = slice(data.aws_availability_zones.available.names, 0, 2)
}

resource "aws_vpc" "this" {
  cidr_block           = var.cidr
  enable_dns_support   = true
  enable_dns_hostnames = true
  tags                 = { Name = var.name }
}

resource "aws_internet_gateway" "this" {
  vpc_id = aws_vpc.this.id
  tags   = { Name = var.name }
}

# ALB and Fargate tasks. Tasks get a public IP for egress (no NAT gateway);
# their security group only admits the ALB.
resource "aws_subnet" "public" {
  count             = 2
  vpc_id            = aws_vpc.this.id
  cidr_block        = cidrsubnet(var.cidr, 8, count.index)
  availability_zone = local.azs[count.index]
  tags              = { Name = "${var.name}-public-${count.index}" }
}

# RDS only: no route to the internet.
resource "aws_subnet" "private" {
  count             = 2
  vpc_id            = aws_vpc.this.id
  cidr_block        = cidrsubnet(var.cidr, 8, count.index + 10)
  availability_zone = local.azs[count.index]
  tags              = { Name = "${var.name}-private-${count.index}" }
}

resource "aws_route_table" "public" {
  vpc_id = aws_vpc.this.id
  route {
    cidr_block = "0.0.0.0/0"
    gateway_id = aws_internet_gateway.this.id
  }
  tags = { Name = "${var.name}-public" }
}

resource "aws_route_table_association" "public" {
  count          = 2
  subnet_id      = aws_subnet.public[count.index].id
  route_table_id = aws_route_table.public.id
}

resource "aws_route_table" "private" {
  vpc_id = aws_vpc.this.id
  tags   = { Name = "${var.name}-private" }
}

resource "aws_route_table_association" "private" {
  count          = 2
  subnet_id      = aws_subnet.private[count.index].id
  route_table_id = aws_route_table.private.id
}

# Free gateway endpoint: S3 traffic never leaves AWS's network.
resource "aws_vpc_endpoint" "s3" {
  vpc_id            = aws_vpc.this.id
  service_name      = "com.amazonaws.${data.aws_region.current.region}.s3"
  vpc_endpoint_type = "Gateway"
  route_table_ids   = [aws_route_table.public.id, aws_route_table.private.id]
}

resource "aws_security_group" "alb" {
  name        = "${var.name}-alb"
  description = "Public HTTPS load balancer"
  vpc_id      = aws_vpc.this.id
}

resource "aws_vpc_security_group_ingress_rule" "alb_https" {
  security_group_id = aws_security_group.alb.id
  cidr_ipv4         = "0.0.0.0/0"
  from_port         = 443
  to_port           = 443
  ip_protocol       = "tcp"
}

resource "aws_vpc_security_group_ingress_rule" "alb_http_redirect" {
  security_group_id = aws_security_group.alb.id
  cidr_ipv4         = "0.0.0.0/0"
  from_port         = 80
  to_port           = 80
  ip_protocol       = "tcp"
}

resource "aws_vpc_security_group_egress_rule" "alb_to_app" {
  security_group_id            = aws_security_group.alb.id
  referenced_security_group_id = aws_security_group.app.id
  from_port                    = 8080
  to_port                      = 8080
  ip_protocol                  = "tcp"
}

resource "aws_security_group" "app" {
  name        = "${var.name}-app"
  description = "ECS tasks (web, worker, migrate)"
  vpc_id      = aws_vpc.this.id
}

resource "aws_vpc_security_group_ingress_rule" "app_from_alb" {
  security_group_id            = aws_security_group.app.id
  referenced_security_group_id = aws_security_group.alb.id
  from_port                    = 8080
  to_port                      = 8080
  ip_protocol                  = "tcp"
}

# ECR, Bedrock, SES, SSM, CloudWatch Logs over HTTPS; RDS inside the VPC.
resource "aws_vpc_security_group_egress_rule" "app_all" {
  security_group_id = aws_security_group.app.id
  cidr_ipv4         = "0.0.0.0/0"
  ip_protocol       = "-1"
}

resource "aws_security_group" "db" {
  name        = "${var.name}-db"
  description = "RDS PostgreSQL, reachable only from the app tasks"
  vpc_id      = aws_vpc.this.id
}

resource "aws_vpc_security_group_ingress_rule" "db_from_app" {
  security_group_id            = aws_security_group.db.id
  referenced_security_group_id = aws_security_group.app.id
  from_port                    = 5432
  to_port                      = 5432
  ip_protocol                  = "tcp"
}
```

- [ ] **Step 3: `infra/modules/network/outputs.tf`**

```hcl
output "vpc_id" {
  value = aws_vpc.this.id
}

output "vpc_cidr" {
  value = aws_vpc.this.cidr_block
}

output "public_subnet_ids" {
  value = aws_subnet.public[*].id
}

output "private_subnet_ids" {
  value = aws_subnet.private[*].id
}

output "alb_security_group_id" {
  value = aws_security_group.alb.id
}

output "app_security_group_id" {
  value = aws_security_group.app.id
}

output "db_security_group_id" {
  value = aws_security_group.db.id
}
```

- [ ] **Step 4: Wire it.** Append to `infra/envs/prod/main.tf`:

```hcl
module "network" {
  source = "../../modules/network"
  name   = local.name
}
```

- [ ] **Step 5: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: red (VPC sin NAT, subredes y grupos de seguridad)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

Expected: `Success! The configuration is valid.`

---

### Task 7: Database module

**Files:**
- Create: `infra/modules/database/main.tf`, `variables.tf`, `outputs.tf`, `versions.tf`
- Modify: `infra/envs/prod/main.tf`

**Interfaces:**
- Consumes: `module.network.private_subnet_ids`, `module.network.db_security_group_id`.
- Produces outputs `host`, `port`, `name`, `username`, `password_parameter_arn`, `instance_id`.

- [ ] **Step 1: `infra/modules/database/versions.tf`**

```hcl
terraform {
  required_providers {
    aws = {
      source = "hashicorp/aws"
    }
    random = {
      source = "hashicorp/random"
    }
  }
}
```

- [ ] **Step 2: `infra/modules/database/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "ssm_prefix" {
  type = string
}

variable "private_subnet_ids" {
  type = list(string)
}

variable "db_security_group_id" {
  type = string
}

variable "engine_version" {
  description = "PostgreSQL major version; must match the parameter group family."
  type        = string
  default     = "17"
}

variable "instance_class" {
  type    = string
  default = "db.t4g.micro"
}
```

- [ ] **Step 3: `infra/modules/database/main.tf`**

```hcl
# Password generated here and read by the tasks from SSM. Not RDS-managed
# Secrets Manager: its default 7-day rotation would break running tasks.
resource "random_password" "master" {
  length  = 32
  special = false
}

resource "aws_ssm_parameter" "db_password" {
  name  = "/${var.ssm_prefix}/DB_PASSWORD"
  type  = "SecureString"
  value = random_password.master.result
}

resource "aws_db_subnet_group" "this" {
  name       = "${var.name}-db"
  subnet_ids = var.private_subnet_ids
}

resource "aws_db_parameter_group" "this" {
  name   = "${var.name}-pg${var.engine_version}"
  family = "postgres${var.engine_version}"

  parameter {
    name  = "rds.force_ssl"
    value = "1"
  }
}

resource "aws_db_instance" "this" {
  identifier     = "${var.name}-db"
  engine         = "postgres"
  engine_version = var.engine_version
  instance_class = var.instance_class

  allocated_storage     = 20
  max_allocated_storage = 100
  storage_type          = "gp3"
  storage_encrypted     = true

  db_name  = "aulaplus"
  username = "aulaplus"
  password = random_password.master.result

  db_subnet_group_name   = aws_db_subnet_group.this.name
  vpc_security_group_ids = [var.db_security_group_id]
  parameter_group_name   = aws_db_parameter_group.this.name
  publicly_accessible    = false
  multi_az               = false

  # 02:00–03:00 and Sunday 03:30 Uruguay time.
  backup_retention_period    = 14
  backup_window              = "05:00-06:00"
  maintenance_window         = "sun:06:30-sun:07:30"
  auto_minor_version_upgrade = true
  copy_tags_to_snapshot      = true

  deletion_protection       = true
  skip_final_snapshot       = false
  final_snapshot_identifier = "${var.name}-db-final"
}
```

- [ ] **Step 4: `infra/modules/database/outputs.tf`**

```hcl
output "host" {
  value = aws_db_instance.this.address
}

output "port" {
  value = aws_db_instance.this.port
}

output "name" {
  value = aws_db_instance.this.db_name
}

output "username" {
  value = aws_db_instance.this.username
}

output "password_parameter_arn" {
  value = aws_ssm_parameter.db_password.arn
}

output "instance_id" {
  value = aws_db_instance.this.identifier
}
```

- [ ] **Step 5: Wire it.** Append to `infra/envs/prod/main.tf`:

```hcl
module "database" {
  source               = "../../modules/database"
  name                 = local.name
  ssm_prefix           = local.ssm_prefix
  private_subnet_ids   = module.network.private_subnet_ids
  db_security_group_id = module.network.db_security_group_id
}
```

- [ ] **Step 6: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: RDS PostgreSQL cifrada con backups de 14 días

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 8: Files bucket and SES

**Files:**
- Create: `infra/modules/storage/main.tf`, `variables.tf`, `outputs.tf`
- Create: `infra/modules/mail/main.tf`, `variables.tf`, `outputs.tf`
- Modify: `infra/envs/prod/main.tf`

**Interfaces:**
- Produces:
  - `module.storage`: outputs `bucket_name`, `bucket_arn`.
  - `module.mail`: outputs `identity_arn`, `from_address`.

- [ ] **Step 1: `infra/modules/storage/variables.tf`**

```hcl
variable "name" {
  type = string
}
```

- [ ] **Step 2: `infra/modules/storage/main.tf`**

```hcl
data "aws_caller_identity" "current" {}

# One bucket for the three private disks (syllabi, reports, materials): the
# app shares AWS_BUCKET across them (api/config/filesystems.php).
resource "aws_s3_bucket" "files" {
  bucket = "${var.name}-files-${data.aws_caller_identity.current.account_id}"
}

resource "aws_s3_bucket_ownership_controls" "files" {
  bucket = aws_s3_bucket.files.id
  rule {
    object_ownership = "BucketOwnerEnforced"
  }
}

resource "aws_s3_bucket_public_access_block" "files" {
  bucket                  = aws_s3_bucket.files.id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

resource "aws_s3_bucket_server_side_encryption_configuration" "files" {
  bucket = aws_s3_bucket.files.id
  rule {
    apply_server_side_encryption_by_default {
      sse_algorithm = "AES256"
    }
  }
}

resource "aws_s3_bucket_versioning" "files" {
  bucket = aws_s3_bucket.files.id
  versioning_configuration {
    status = "Enabled"
  }
}

resource "aws_s3_bucket_lifecycle_configuration" "files" {
  bucket = aws_s3_bucket.files.id

  rule {
    id     = "expire-old-versions"
    status = "Enabled"
    filter {}
    noncurrent_version_expiration {
      noncurrent_days = 30
    }
    abort_incomplete_multipart_upload {
      days_after_initiation = 7
    }
  }
}

data "aws_iam_policy_document" "files" {
  statement {
    sid       = "TlsOnly"
    effect    = "Deny"
    actions   = ["s3:*"]
    resources = [aws_s3_bucket.files.arn, "${aws_s3_bucket.files.arn}/*"]
    principals {
      type        = "*"
      identifiers = ["*"]
    }
    condition {
      test     = "Bool"
      variable = "aws:SecureTransport"
      values   = ["false"]
    }
  }
}

resource "aws_s3_bucket_policy" "files" {
  bucket     = aws_s3_bucket.files.id
  policy     = data.aws_iam_policy_document.files.json
  depends_on = [aws_s3_bucket_public_access_block.files]
}
```

- [ ] **Step 3: `infra/modules/storage/outputs.tf`**

```hcl
output "bucket_name" {
  value = aws_s3_bucket.files.bucket
}

output "bucket_arn" {
  value = aws_s3_bucket.files.arn
}
```

- [ ] **Step 4: `infra/modules/mail/variables.tf`**

```hcl
variable "domain" {
  type = string
}

variable "zone_id" {
  type = string
}
```

- [ ] **Step 5: `infra/modules/mail/main.tf`**

```hcl
data "aws_region" "current" {}

resource "aws_sesv2_email_identity" "domain" {
  email_identity = var.domain

  dkim_signing_attributes {
    next_signing_key_length = "RSA_2048_BIT"
  }
}

resource "aws_route53_record" "dkim" {
  count   = 3
  zone_id = var.zone_id
  name    = "${aws_sesv2_email_identity.domain.dkim_signing_attributes[0].tokens[count.index]}._domainkey.${var.domain}"
  type    = "CNAME"
  ttl     = 1800
  records = ["${aws_sesv2_email_identity.domain.dkim_signing_attributes[0].tokens[count.index]}.dkim.amazonses.com"]
}

resource "aws_sesv2_email_identity_mail_from_attributes" "domain" {
  email_identity   = aws_sesv2_email_identity.domain.email_identity
  mail_from_domain = "mail.${var.domain}"
}

resource "aws_route53_record" "mail_from_mx" {
  zone_id = var.zone_id
  name    = "mail.${var.domain}"
  type    = "MX"
  ttl     = 1800
  records = ["10 feedback-smtp.${data.aws_region.current.region}.amazonses.com"]
}

resource "aws_route53_record" "mail_from_spf" {
  zone_id = var.zone_id
  name    = "mail.${var.domain}"
  type    = "TXT"
  ttl     = 1800
  records = ["v=spf1 include:amazonses.com ~all"]
}

resource "aws_route53_record" "dmarc" {
  zone_id = var.zone_id
  name    = "_dmarc.${var.domain}"
  type    = "TXT"
  ttl     = 1800
  records = ["v=DMARC1; p=none;"]
}
```

- [ ] **Step 6: `infra/modules/mail/outputs.tf`**

```hcl
output "identity_arn" {
  value = aws_sesv2_email_identity.domain.arn
}

output "from_address" {
  value = "no-reply@${var.domain}"
}
```

- [ ] **Step 7: Wire them.** Append to `infra/envs/prod/main.tf`:

```hcl
module "storage" {
  source = "../../modules/storage"
  name   = local.name
}

module "mail" {
  source  = "../../modules/mail"
  domain  = var.domain
  zone_id = aws_route53_zone.main.zone_id
}
```

- [ ] **Step 8: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: bucket privado de archivos y SES con DKIM

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: Backend module (ECR, ECS, ALB, IAM, task definitions)

**Files:**
- Create: `infra/modules/backend/versions.tf`, `variables.tf`, `iam.tf`, `alb.tf`, `ecs.tf`, `outputs.tf`
- Modify: `infra/envs/prod/main.tf`

**Interfaces:**
- Consumes: outputs of network, database, storage and mail; `aws_route53_zone.main.zone_id`.
- Produces outputs:
  - `ecr_repository_name`, `ecr_repository_arn`, `cluster_name`, `cluster_arn`, `web_service_name`, `worker_service_name`.
  - `task_family_prefix` (`aulaplus-prod`, so families are `aulaplus-prod-web`, `-worker` and `-migrate`).
  - `task_definition_arns` (all three), `execution_role_arn`, `task_role_arn`, `alb_arn_suffix`, `target_group_arn_suffix`.

- [ ] **Step 1: `infra/modules/backend/versions.tf`**

```hcl
terraform {
  required_providers {
    aws = {
      source = "hashicorp/aws"
    }
    random = {
      source = "hashicorp/random"
    }
  }
}
```

- [ ] **Step 2: `infra/modules/backend/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "ssm_prefix" {
  type = string
}

variable "vpc_id" {
  type = string
}

variable "vpc_cidr" {
  type = string
}

variable "public_subnet_ids" {
  type = list(string)
}

variable "alb_security_group_id" {
  type = string
}

variable "app_security_group_id" {
  type = string
}

variable "zone_id" {
  type = string
}

variable "api_domain" {
  type = string
}

variable "app_domain" {
  type = string
}

variable "cookie_domain" {
  description = "Parent domain shared by app. and api. (e.g. .aulaplus.com.uy)."
  type        = string
}

variable "db" {
  type = object({
    host                   = string
    port                   = number
    name                   = string
    username               = string
    password_parameter_arn = string
  })
}

variable "files_bucket" {
  type = object({
    name = string
    arn  = string
  })
}

variable "ses_identity_arn" {
  type = string
}

variable "mail_from_address" {
  type = string
}

variable "bedrock_model" {
  type = string
}

variable "support_notify_emails" {
  type = string
}

variable "running" {
  type = bool
}

variable "image_tag" {
  description = "Only used when Terraform first creates the task definitions; CI swaps the image afterwards."
  type        = string
  default     = "bootstrap"
}

variable "log_retention_days" {
  type    = number
  default = 90
}
```

- [ ] **Step 3: `infra/modules/backend/iam.tf`**

```hcl
data "aws_caller_identity" "current" {}

data "aws_region" "current" {}

locals {
  account_id = data.aws_caller_identity.current.account_id
  region     = data.aws_region.current.region
}

data "aws_iam_policy_document" "ecs_tasks_assume" {
  statement {
    actions = ["sts:AssumeRole"]
    principals {
      type        = "Service"
      identifiers = ["ecs-tasks.amazonaws.com"]
    }
  }
}

# --- Execution role: ECS itself (pull image, write logs, read secrets) ---
resource "aws_iam_role" "execution" {
  name               = "${var.name}-ecs-execution"
  assume_role_policy = data.aws_iam_policy_document.ecs_tasks_assume.json
}

resource "aws_iam_role_policy_attachment" "execution_managed" {
  role       = aws_iam_role.execution.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
}

data "aws_iam_policy_document" "execution_secrets" {
  statement {
    actions   = ["ssm:GetParameters"]
    resources = [aws_ssm_parameter.app_key.arn, var.db.password_parameter_arn]
  }
}

resource "aws_iam_role_policy" "execution_secrets" {
  name   = "read-app-secrets"
  role   = aws_iam_role.execution.id
  policy = data.aws_iam_policy_document.execution_secrets.json
}

# --- Task role: what the Laravel app may do ---
resource "aws_iam_role" "task" {
  name               = "${var.name}-app"
  assume_role_policy = data.aws_iam_policy_document.ecs_tasks_assume.json
}

data "aws_iam_policy_document" "task" {
  statement {
    sid       = "FilesBucketList"
    actions   = ["s3:ListBucket"]
    resources = [var.files_bucket.arn]
  }

  statement {
    sid       = "FilesBucketObjects"
    actions   = ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"]
    resources = ["${var.files_bucket.arn}/*"]
  }

  statement {
    sid       = "SendMail"
    actions   = ["ses:SendEmail", "ses:SendRawEmail"]
    resources = [var.ses_identity_arn]
  }

  # EU inference profiles only; the profile fans out to EU regions only.
  statement {
    sid     = "BedrockEuOnly"
    actions = ["bedrock:InvokeModel", "bedrock:InvokeModelWithResponseStream"]
    resources = [
      "arn:aws:bedrock:${local.region}:${local.account_id}:inference-profile/eu.anthropic.*",
      "arn:aws:bedrock:eu-*::foundation-model/anthropic.*",
    ]
  }

  # ECS Exec (php artisan app:create-user).
  statement {
    sid = "EcsExec"
    actions = [
      "ssmmessages:CreateControlChannel",
      "ssmmessages:CreateDataChannel",
      "ssmmessages:OpenControlChannel",
      "ssmmessages:OpenDataChannel",
    ]
    resources = ["*"]
  }
}

resource "aws_iam_role_policy" "task" {
  name   = "app"
  role   = aws_iam_role.task.id
  policy = data.aws_iam_policy_document.task.json
}
```

- [ ] **Step 4: `infra/modules/backend/alb.tf`**

```hcl
resource "aws_acm_certificate" "api" {
  domain_name       = var.api_domain
  validation_method = "DNS"
  lifecycle {
    create_before_destroy = true
  }
}

resource "aws_route53_record" "api_validation" {
  for_each = { for o in aws_acm_certificate.api.domain_validation_options : o.domain_name => o }

  zone_id         = var.zone_id
  name            = each.value.resource_record_name
  type            = each.value.resource_record_type
  records         = [each.value.resource_record_value]
  ttl             = 300
  allow_overwrite = true
}

resource "aws_acm_certificate_validation" "api" {
  certificate_arn         = aws_acm_certificate.api.arn
  validation_record_fqdns = [for r in aws_route53_record.api_validation : r.fqdn]
}

# Public ALB in Ireland: TLS for every request with personal data terminates
# in the EU.
resource "aws_lb" "api" {
  name                       = "${var.name}-api"
  load_balancer_type         = "application"
  internal                   = false
  subnets                    = var.public_subnet_ids
  security_groups            = [var.alb_security_group_id]
  idle_timeout               = 120
  drop_invalid_header_fields = true
  enable_deletion_protection = true
}

resource "aws_lb_target_group" "web" {
  name                 = "${var.name}-web"
  port                 = 8080
  protocol             = "HTTP"
  target_type          = "ip"
  vpc_id               = var.vpc_id
  deregistration_delay = 30

  health_check {
    path                = "/up"
    matcher             = "200"
    interval            = 15
    healthy_threshold   = 2
    unhealthy_threshold = 3
  }
}

resource "aws_lb_listener" "https" {
  load_balancer_arn = aws_lb.api.arn
  port              = 443
  protocol          = "HTTPS"
  ssl_policy        = "ELBSecurityPolicy-TLS13-1-2-2021-06"
  certificate_arn   = aws_acm_certificate_validation.api.certificate_arn

  default_action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.web.arn
  }
}

resource "aws_lb_listener" "http" {
  load_balancer_arn = aws_lb.api.arn
  port              = 80
  protocol          = "HTTP"

  default_action {
    type = "redirect"
    redirect {
      port        = "443"
      protocol    = "HTTPS"
      status_code = "HTTP_301"
    }
  }
}

resource "aws_route53_record" "api" {
  zone_id = var.zone_id
  name    = var.api_domain
  type    = "A"

  alias {
    name                   = aws_lb.api.dns_name
    zone_id                = aws_lb.api.zone_id
    evaluate_target_health = true
  }
}
```

- [ ] **Step 5: `infra/modules/backend/ecs.tf`**

```hcl
resource "random_bytes" "app_key" {
  length = 32
}

resource "aws_ssm_parameter" "app_key" {
  name  = "/${var.ssm_prefix}/APP_KEY"
  type  = "SecureString"
  value = "base64:${random_bytes.app_key.base64}"
}

resource "aws_ecr_repository" "api" {
  name                 = "${var.name}-api"
  image_tag_mutability = "IMMUTABLE"
  image_scanning_configuration {
    scan_on_push = true
  }
}

resource "aws_ecr_lifecycle_policy" "api" {
  repository = aws_ecr_repository.api.name
  policy = jsonencode({
    rules = [{
      rulePriority = 1
      description  = "Keep the last 20 images"
      selection    = { tagStatus = "any", countType = "imageCountMoreThan", countNumber = 20 }
      action       = { type = "expire" }
    }]
  })
}

resource "aws_cloudwatch_log_group" "api" {
  name              = "/${var.ssm_prefix}/api"
  retention_in_days = var.log_retention_days
}

resource "aws_ecs_cluster" "this" {
  name = var.name
  setting {
    name  = "containerInsights"
    value = "disabled"
  }
}

locals {
  environment = [for k, v in {
    APP_NAME                    = "Aula+"
    APP_ENV                     = "production"
    APP_DEBUG                   = "false"
    APP_URL                     = "https://${var.api_domain}"
    FRONTEND_URL                = "https://${var.app_domain}"
    APP_LOCALE                  = "es"
    APP_FALLBACK_LOCALE         = "en"
    SCHOOL_TIMEZONE             = "America/Montevideo"
    TRUSTED_PROXIES             = var.vpc_cidr
    SANCTUM_STATEFUL_DOMAINS    = var.app_domain
    SESSION_DRIVER              = "database"
    SESSION_DOMAIN              = var.cookie_domain
    SESSION_SECURE_COOKIE       = "true"
    CACHE_STORE                 = "database"
    QUEUE_CONNECTION            = "database"
    LOG_CHANNEL                 = "stderr"
    LOG_LEVEL                   = "info"
    DB_CONNECTION               = "pgsql"
    DB_HOST                     = var.db.host
    DB_PORT                     = tostring(var.db.port)
    DB_DATABASE                 = var.db.name
    DB_USERNAME                 = var.db.username
    DB_SSLMODE                  = "require"
    AWS_DEFAULT_REGION          = local.region
    AWS_BUCKET                  = var.files_bucket.name
    AWS_USE_PATH_STYLE_ENDPOINT = "false"
    SYLLABUS_DISK               = "s3"
    REPORT_DISK                 = "s3"
    MATERIAL_DISK               = "s3"
    MAIL_MAILER                 = "ses"
    MAIL_FROM_ADDRESS           = var.mail_from_address
    MAIL_FROM_NAME              = "Aula+"
    SUPPORT_NOTIFY_EMAILS       = var.support_notify_emails
    AI_PROVIDER                 = "bedrock"
    BEDROCK_AUTH                = "iam"
    BEDROCK_REGION              = local.region
    BEDROCK_MODEL               = var.bedrock_model
  } : { name = k, value = v }]

  secrets = [
    { name = "APP_KEY", valueFrom = aws_ssm_parameter.app_key.arn },
    { name = "DB_PASSWORD", valueFrom = var.db.password_parameter_arn },
  ]

  container_base = {
    image       = "${aws_ecr_repository.api.repository_url}:${var.image_tag}"
    essential   = true
    environment = local.environment
    secrets     = local.secrets
  }

  log_options = {
    "awslogs-group"  = aws_cloudwatch_log_group.api.name
    "awslogs-region" = local.region
  }
}

resource "aws_ecs_task_definition" "web" {
  family                   = "${var.name}-web"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  container_definitions = jsonencode([merge(local.container_base, {
    name             = "web"
    portMappings     = [{ containerPort = 8080, protocol = "tcp" }]
    logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "web" }) }
  })])
}

# One task, two containers: the queue worker and the only scheduler.
resource "aws_ecs_task_definition" "worker" {
  family                   = "${var.name}-worker"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  container_definitions = jsonencode([
    merge(local.container_base, {
      name             = "queue"
      command          = ["php", "/var/www/html/artisan", "queue:work", "--sleep=3", "--max-time=3600"]
      stopTimeout      = 120
      logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "queue" }) }
    }),
    merge(local.container_base, {
      name             = "scheduler"
      command          = ["php", "/var/www/html/artisan", "schedule:work"]
      stopTimeout      = 30
      logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "scheduler" }) }
    }),
  ])
}

# Run once per deploy by CI (no service).
resource "aws_ecs_task_definition" "migrate" {
  family                   = "${var.name}-migrate"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  container_definitions = jsonencode([merge(local.container_base, {
    name             = "migrate"
    command          = ["sh", "-c", "php /var/www/html/artisan migrate --force && php /var/www/html/artisan db:seed --force"]
    logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "migrate" }) }
  })])
}

resource "aws_ecs_service" "web" {
  name                               = "${var.name}-web"
  cluster                            = aws_ecs_cluster.this.id
  task_definition                    = aws_ecs_task_definition.web.arn
  desired_count                      = var.running ? 1 : 0
  launch_type                        = "FARGATE"
  enable_execute_command             = true
  health_check_grace_period_seconds  = 60
  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  network_configuration {
    subnets          = var.public_subnet_ids
    security_groups  = [var.app_security_group_id]
    assign_public_ip = true
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.web.arn
    container_name   = "web"
    container_port   = 8080
  }

  # CI registers new revisions with the new image.
  lifecycle {
    ignore_changes = [task_definition]
  }

  depends_on = [aws_lb_listener.https]
}

# Stop-then-start: two schedulers must never run at once.
resource "aws_ecs_service" "worker" {
  name                               = "${var.name}-worker"
  cluster                            = aws_ecs_cluster.this.id
  task_definition                    = aws_ecs_task_definition.worker.arn
  desired_count                      = var.running ? 1 : 0
  launch_type                        = "FARGATE"
  enable_execute_command             = true
  deployment_minimum_healthy_percent = 0
  deployment_maximum_percent         = 100

  network_configuration {
    subnets          = var.public_subnet_ids
    security_groups  = [var.app_security_group_id]
    assign_public_ip = true
  }

  lifecycle {
    ignore_changes = [task_definition]
  }
}
```

- [ ] **Step 6: `infra/modules/backend/outputs.tf`**

```hcl
output "ecr_repository_name" {
  value = aws_ecr_repository.api.name
}

output "ecr_repository_arn" {
  value = aws_ecr_repository.api.arn
}

output "cluster_name" {
  value = aws_ecs_cluster.this.name
}

output "cluster_arn" {
  value = aws_ecs_cluster.this.arn
}

output "web_service_name" {
  value = aws_ecs_service.web.name
}

output "worker_service_name" {
  value = aws_ecs_service.worker.name
}

output "task_family_prefix" {
  value = var.name
}

output "task_definition_arns" {
  value = [aws_ecs_task_definition.web.arn, aws_ecs_task_definition.worker.arn, aws_ecs_task_definition.migrate.arn]
}

output "execution_role_arn" {
  value = aws_iam_role.execution.arn
}

output "task_role_arn" {
  value = aws_iam_role.task.arn
}

output "alb_arn_suffix" {
  value = aws_lb.api.arn_suffix
}

output "target_group_arn_suffix" {
  value = aws_lb_target_group.web.arn_suffix
}
```

- [ ] **Step 7: Wire it.** Append to `infra/envs/prod/main.tf`:

```hcl
module "backend" {
  source                = "../../modules/backend"
  name                  = local.name
  ssm_prefix            = local.ssm_prefix
  vpc_id                = module.network.vpc_id
  vpc_cidr              = module.network.vpc_cidr
  public_subnet_ids     = module.network.public_subnet_ids
  alb_security_group_id = module.network.alb_security_group_id
  app_security_group_id = module.network.app_security_group_id
  zone_id               = aws_route53_zone.main.zone_id
  api_domain            = local.api_domain
  app_domain            = local.app_domain
  cookie_domain         = ".${var.domain}"
  db = {
    host                   = module.database.host
    port                   = module.database.port
    name                   = module.database.name
    username               = module.database.username
    password_parameter_arn = module.database.password_parameter_arn
  }
  files_bucket = {
    name = module.storage.bucket_name
    arn  = module.storage.bucket_arn
  }
  ses_identity_arn      = module.mail.identity_arn
  mail_from_address     = module.mail.from_address
  bedrock_model         = var.bedrock_model
  support_notify_emails = var.support_notify_emails
  running               = var.running
}
```

- [ ] **Step 8: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: API en ECS Fargate con ALB, worker con scheduler y tarea de migración

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

If `validate` rejects an attribute name (provider 6.x renames), fix it against the provider docs for that resource, and do not change the behaviour. Known 6.x change: `aws_region` exposes `.region`, not `.name`.

---

### Task 10: Frontend module (S3 + CloudFront)

**Files:**
- Create: `infra/modules/frontend/versions.tf`, `variables.tf`, `main.tf`, `spa-routes.js`, `outputs.tf`
- Modify: `infra/envs/prod/main.tf`

**Interfaces:**
- Produces outputs `bucket_name`, `bucket_arn`, `distribution_id`, `distribution_arn`.

- [ ] **Step 1: `infra/modules/frontend/versions.tf`**

```hcl
terraform {
  required_providers {
    aws = {
      source                = "hashicorp/aws"
      configuration_aliases = [aws.us_east_1]
    }
  }
}
```

- [ ] **Step 2: `infra/modules/frontend/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "app_domain" {
  type = string
}

variable "zone_id" {
  type = string
}
```

- [ ] **Step 3: `infra/modules/frontend/spa-routes.js`** (replaces the `web/vercel.json` rewrite)

```js
// Client-side routes (no file extension in the last segment) get the SPA
// shell; real files (assets, favicon) pass through untouched.
function handler(event) {
  var request = event.request;
  var last = request.uri.split('/').pop();
  if (last.indexOf('.') === -1) {
    request.uri = '/index.html';
  }
  return request;
}
```

- [ ] **Step 4: `infra/modules/frontend/main.tf`**

```hcl
data "aws_caller_identity" "current" {}

resource "aws_s3_bucket" "web" {
  bucket = "${var.name}-web-${data.aws_caller_identity.current.account_id}"
}

resource "aws_s3_bucket_ownership_controls" "web" {
  bucket = aws_s3_bucket.web.id
  rule {
    object_ownership = "BucketOwnerEnforced"
  }
}

resource "aws_s3_bucket_public_access_block" "web" {
  bucket                  = aws_s3_bucket.web.id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

resource "aws_s3_bucket_server_side_encryption_configuration" "web" {
  bucket = aws_s3_bucket.web.id
  rule {
    apply_server_side_encryption_by_default {
      sse_algorithm = "AES256"
    }
  }
}

resource "aws_acm_certificate" "app" {
  provider          = aws.us_east_1
  domain_name       = var.app_domain
  validation_method = "DNS"
  lifecycle {
    create_before_destroy = true
  }
}

resource "aws_route53_record" "app_validation" {
  for_each = { for o in aws_acm_certificate.app.domain_validation_options : o.domain_name => o }

  zone_id         = var.zone_id
  name            = each.value.resource_record_name
  type            = each.value.resource_record_type
  records         = [each.value.resource_record_value]
  ttl             = 300
  allow_overwrite = true
}

resource "aws_acm_certificate_validation" "app" {
  provider                = aws.us_east_1
  certificate_arn         = aws_acm_certificate.app.arn
  validation_record_fqdns = [for r in aws_route53_record.app_validation : r.fqdn]
}

resource "aws_cloudfront_origin_access_control" "web" {
  name                              = "${var.name}-web"
  origin_access_control_origin_type = "s3"
  signing_behavior                  = "always"
  signing_protocol                  = "sigv4"
}

resource "aws_cloudfront_function" "spa_routes" {
  name    = "${var.name}-spa-routes"
  runtime = "cloudfront-js-2.0"
  publish = true
  code    = file("${path.module}/spa-routes.js")
}

resource "aws_cloudfront_response_headers_policy" "security" {
  name = "${var.name}-security"

  security_headers_config {
    strict_transport_security {
      access_control_max_age_sec = 63072000
      include_subdomains         = true
      preload                    = false
      override                   = true
    }
    content_type_options {
      override = true
    }
    frame_options {
      frame_option = "DENY"
      override     = true
    }
    referrer_policy {
      referrer_policy = "strict-origin-when-cross-origin"
      override        = true
    }
  }
}

data "aws_cloudfront_cache_policy" "optimized" {
  name = "Managed-CachingOptimized"
}

# Static files only: the API is NOT behind CloudFront (TLS for personal data
# terminates at the ALB in Ireland).
resource "aws_cloudfront_distribution" "app" {
  enabled             = true
  is_ipv6_enabled     = true
  http_version        = "http2and3"
  price_class         = "PriceClass_All"
  aliases             = [var.app_domain]
  default_root_object = "index.html"
  comment             = "${var.name} SPA (static only)"

  origin {
    domain_name              = aws_s3_bucket.web.bucket_regional_domain_name
    origin_id                = "web"
    origin_access_control_id = aws_cloudfront_origin_access_control.web.id
  }

  default_cache_behavior {
    target_origin_id           = "web"
    viewer_protocol_policy     = "redirect-to-https"
    allowed_methods            = ["GET", "HEAD"]
    cached_methods             = ["GET", "HEAD"]
    compress                   = true
    cache_policy_id            = data.aws_cloudfront_cache_policy.optimized.id
    response_headers_policy_id = aws_cloudfront_response_headers_policy.security.id

    function_association {
      event_type   = "viewer-request"
      function_arn = aws_cloudfront_function.spa_routes.arn
    }
  }

  restrictions {
    geo_restriction {
      restriction_type = "none"
    }
  }

  viewer_certificate {
    acm_certificate_arn      = aws_acm_certificate_validation.app.certificate_arn
    ssl_support_method       = "sni-only"
    minimum_protocol_version = "TLSv1.2_2021"
  }
}

data "aws_iam_policy_document" "web" {
  statement {
    sid       = "CloudFrontRead"
    actions   = ["s3:GetObject"]
    resources = ["${aws_s3_bucket.web.arn}/*"]
    principals {
      type        = "Service"
      identifiers = ["cloudfront.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "AWS:SourceArn"
      values   = [aws_cloudfront_distribution.app.arn]
    }
  }

  statement {
    sid       = "TlsOnly"
    effect    = "Deny"
    actions   = ["s3:*"]
    resources = [aws_s3_bucket.web.arn, "${aws_s3_bucket.web.arn}/*"]
    principals {
      type        = "*"
      identifiers = ["*"]
    }
    condition {
      test     = "Bool"
      variable = "aws:SecureTransport"
      values   = ["false"]
    }
  }
}

resource "aws_s3_bucket_policy" "web" {
  bucket     = aws_s3_bucket.web.id
  policy     = data.aws_iam_policy_document.web.json
  depends_on = [aws_s3_bucket_public_access_block.web]
}

resource "aws_route53_record" "app" {
  for_each = toset(["A", "AAAA"])

  zone_id = var.zone_id
  name    = var.app_domain
  type    = each.key

  alias {
    name                   = aws_cloudfront_distribution.app.domain_name
    zone_id                = aws_cloudfront_distribution.app.hosted_zone_id
    evaluate_target_health = false
  }
}
```

- [ ] **Step 5: `infra/modules/frontend/outputs.tf`**

```hcl
output "bucket_name" {
  value = aws_s3_bucket.web.bucket
}

output "bucket_arn" {
  value = aws_s3_bucket.web.arn
}

output "distribution_id" {
  value = aws_cloudfront_distribution.app.id
}

output "distribution_arn" {
  value = aws_cloudfront_distribution.app.arn
}
```

- [ ] **Step 6: Wire it.** Append to `infra/envs/prod/main.tf`:

```hcl
module "frontend" {
  source     = "../../modules/frontend"
  name       = local.name
  app_domain = local.app_domain
  zone_id    = aws_route53_zone.main.zone_id
  providers = {
    aws           = aws
    aws.us_east_1 = aws.us_east_1
  }
}
```

- [ ] **Step 7: Check the function logic.**

```bash
node -e '
const src = require("fs").readFileSync("infra/modules/frontend/spa-routes.js","utf8");
const handler = new Function(src + "; return handler;")();
for (const [uri, want] of [["/", "/index.html"], ["/grupos/12", "/index.html"], ["/aceptar-invitacion", "/index.html"], ["/assets/index-abc123.js", "/assets/index-abc123.js"], ["/favicon.svg", "/favicon.svg"]]) {
  const got = handler({ request: { uri } }).uri;
  if (got !== want) { console.error("FAIL", uri, got); process.exit(1); }
}
console.log("ok");'
```

Expected: `ok`. `/` maps to `/index.html`, which matches `default_root_object`.

- [ ] **Step 8: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: SPA en S3 privado + CloudFront (solo estáticos)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 11: CI/CD — GitHub OIDC role and deploy workflow

**Files:**
- Create: `infra/modules/ci/main.tf`, `variables.tf`, `outputs.tf`
- Modify: `infra/envs/prod/main.tf`, `infra/envs/prod/outputs.tf`
- Create: `infra/scripts/set-github-vars.sh`
- Create: `.github/workflows/deploy.yml`
- Modify: `.github/workflows/ci.yml` (reusable, no CI on push to main)

**Interfaces:**
- Consumes: backend outputs (ECR, cluster, services, task families, role ARNs) and frontend outputs (bucket, distribution).
- Produces:
  - Output `github_variables` (map). The script stores it as GitHub environment `production` variables: `AWS_DEPLOY_ROLE_ARN`, `ECR_REPOSITORY`, `ECS_CLUSTER`, `ECS_PREFIX`, `SUBNETS`, `APP_SECURITY_GROUP`, `FRONTEND_BUCKET`, `CLOUDFRONT_DISTRIBUTION_ID`, `VITE_API_URL`.
  - The deploy workflow reads them as `vars.*`.

- [ ] **Step 1: `infra/modules/ci/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "github_repository" {
  type = string
}

variable "ecr_repository_arn" {
  type = string
}

variable "cluster_arn" {
  type = string
}

variable "task_family_prefix" {
  type = string
}

variable "pass_role_arns" {
  type = list(string)
}

variable "frontend_bucket_arn" {
  type = string
}

variable "distribution_arn" {
  type = string
}
```

- [ ] **Step 2: `infra/modules/ci/main.tf`**

```hcl
data "aws_caller_identity" "current" {}

data "aws_region" "current" {}

resource "aws_iam_openid_connect_provider" "github" {
  url            = "https://token.actions.githubusercontent.com"
  client_id_list = ["sts.amazonaws.com"]
}

# Only jobs in the GitHub environment "production" (restricted to main) can
# assume this role. No AWS keys stored in GitHub.
data "aws_iam_policy_document" "assume" {
  statement {
    actions = ["sts:AssumeRoleWithWebIdentity"]
    principals {
      type        = "Federated"
      identifiers = [aws_iam_openid_connect_provider.github.arn]
    }
    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:aud"
      values   = ["sts.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:sub"
      values   = ["repo:${var.github_repository}:environment:production"]
    }
  }
}

resource "aws_iam_role" "deploy" {
  name                 = "${var.name}-github-deploy"
  assume_role_policy   = data.aws_iam_policy_document.assume.json
  max_session_duration = 3600
}

locals {
  account_id = data.aws_caller_identity.current.account_id
  region     = data.aws_region.current.region
}

data "aws_iam_policy_document" "deploy" {
  statement {
    sid       = "EcrLogin"
    actions   = ["ecr:GetAuthorizationToken"]
    resources = ["*"]
  }

  statement {
    sid = "EcrPush"
    actions = [
      "ecr:BatchCheckLayerAvailability",
      "ecr:BatchGetImage",
      "ecr:CompleteLayerUpload",
      "ecr:GetDownloadUrlForLayer",
      "ecr:InitiateLayerUpload",
      "ecr:PutImage",
      "ecr:UploadLayerPart",
    ]
    resources = [var.ecr_repository_arn]
  }

  statement {
    sid       = "TaskDefinitions"
    actions   = ["ecs:DescribeTaskDefinition", "ecs:RegisterTaskDefinition"]
    resources = ["*"]
  }

  statement {
    sid     = "RunMigrations"
    actions = ["ecs:RunTask"]
    resources = [
      "arn:aws:ecs:${local.region}:${local.account_id}:task-definition/${var.task_family_prefix}-migrate:*",
    ]
    condition {
      test     = "ArnEquals"
      variable = "ecs:cluster"
      values   = [var.cluster_arn]
    }
  }

  statement {
    sid       = "WatchTasks"
    actions   = ["ecs:DescribeTasks"]
    resources = ["arn:aws:ecs:${local.region}:${local.account_id}:task/${element(split("/", var.cluster_arn), 1)}/*"]
  }

  statement {
    sid     = "UpdateServices"
    actions = ["ecs:UpdateService", "ecs:DescribeServices"]
    resources = [
      "arn:aws:ecs:${local.region}:${local.account_id}:service/${element(split("/", var.cluster_arn), 1)}/${var.task_family_prefix}-web",
      "arn:aws:ecs:${local.region}:${local.account_id}:service/${element(split("/", var.cluster_arn), 1)}/${var.task_family_prefix}-worker",
    ]
  }

  statement {
    sid       = "PassTaskRoles"
    actions   = ["iam:PassRole"]
    resources = var.pass_role_arns
    condition {
      test     = "StringEquals"
      variable = "iam:PassedToService"
      values   = ["ecs-tasks.amazonaws.com"]
    }
  }

  statement {
    sid       = "PublishSpa"
    actions   = ["s3:ListBucket"]
    resources = [var.frontend_bucket_arn]
  }

  statement {
    sid       = "PublishSpaObjects"
    actions   = ["s3:PutObject", "s3:DeleteObject"]
    resources = ["${var.frontend_bucket_arn}/*"]
  }

  statement {
    sid       = "InvalidateSpa"
    actions   = ["cloudfront:CreateInvalidation"]
    resources = [var.distribution_arn]
  }
}

resource "aws_iam_role_policy" "deploy" {
  name   = "deploy"
  role   = aws_iam_role.deploy.id
  policy = data.aws_iam_policy_document.deploy.json
}
```

- [ ] **Step 3: `infra/modules/ci/outputs.tf`**

```hcl
output "deploy_role_arn" {
  value = aws_iam_role.deploy.arn
}
```

- [ ] **Step 4: Wire it.**
  1. Append to `infra/envs/prod/main.tf`:

```hcl
module "ci" {
  source              = "../../modules/ci"
  name                = local.name
  github_repository   = var.github_repository
  ecr_repository_arn  = module.backend.ecr_repository_arn
  cluster_arn         = module.backend.cluster_arn
  task_family_prefix  = module.backend.task_family_prefix
  pass_role_arns      = [module.backend.execution_role_arn, module.backend.task_role_arn]
  frontend_bucket_arn = module.frontend.bucket_arn
  distribution_arn    = module.frontend.distribution_arn
}
```

  2. Append to `infra/envs/prod/outputs.tf`:

```hcl
output "github_variables" {
  description = "Non-secret values for the GitHub environment 'production' (infra/scripts/set-github-vars.sh)."
  value = {
    AWS_DEPLOY_ROLE_ARN        = module.ci.deploy_role_arn
    ECR_REPOSITORY             = module.backend.ecr_repository_name
    ECS_CLUSTER                = module.backend.cluster_name
    ECS_PREFIX                 = module.backend.task_family_prefix
    SUBNETS                    = join(",", module.network.public_subnet_ids)
    APP_SECURITY_GROUP         = module.network.app_security_group_id
    FRONTEND_BUCKET            = module.frontend.bucket_name
    CLOUDFRONT_DISTRIBUTION_ID = module.frontend.distribution_id
    VITE_API_URL               = "https://${local.api_domain}"
  }
}
```

- [ ] **Step 5: `infra/scripts/set-github-vars.sh`**

```bash
#!/usr/bin/env bash
# Copies the Terraform output `github_variables` into the GitHub environment
# "production" (non-secret values only). Run from the repo root after apply.
set -euo pipefail

repo="Aula-Plus/aulaPlus"
outputs="$(terraform -chdir=infra/envs/prod output -json github_variables)"

echo "$outputs" | jq -r 'to_entries[] | "\(.key)\t\(.value)"' |
  while IFS=$'\t' read -r key value; do
    gh variable set "$key" --env production --repo "$repo" --body "$value"
    echo "set $key"
  done
```

Then run `chmod +x infra/scripts/set-github-vars.sh`.

- [ ] **Step 6: `.github/workflows/deploy.yml` and the `ci.yml` change.**

Deploys run on push to `main` (a `workflow_run` trigger always runs on the default branch, `develop`, which the `production` environment rejects). `deploy.yml` calls `ci.yml` as a reusable workflow and deploys only if it passes. In `ci.yml`: add `workflow_call:` under `on:`, change `push: branches` to `[develop]` (main gets CI through `deploy.yml`; PRs keep `pull_request`), and set `cancel-in-progress: ${{ github.ref != 'refs/heads/main' }}` so a run on main is never cancelled mid-deploy. Every `vars.*` / step output used in a `run:` script is passed through `env:`. After `services-stable`, a verification step fails the job if the services are not on the new task definitions (circuit-breaker rollback).

```yaml
name: Deploy

on:
  push:
    branches: [main]
  workflow_dispatch:

concurrency:
  group: deploy-production
  cancel-in-progress: false

permissions:
  id-token: write
  contents: read

jobs:
  ci:
    name: CI
    uses: ./.github/workflows/ci.yml

  deploy:
    name: Deploy to AWS (eu-west-1)
    needs: ci
    if: github.ref == 'refs/heads/main'
    runs-on: ubuntu-latest
    environment: production
    env:
      AWS_REGION: eu-west-1
      SHA: ${{ github.sha }}
    steps:
      - uses: actions/checkout@v7
        with:
          ref: ${{ env.SHA }}

      - name: AWS credentials (OIDC, no stored keys)
        uses: aws-actions/configure-aws-credentials@v6
        with:
          role-to-assume: ${{ vars.AWS_DEPLOY_ROLE_ARN }}
          aws-region: ${{ env.AWS_REGION }}

      - name: Log in to ECR
        id: ecr
        uses: aws-actions/amazon-ecr-login@v2

      # ECR tags are immutable: a re-run of the same SHA reuses the already pushed image.
      - name: Check whether the image tag already exists
        id: image
        env:
          ECR_REPOSITORY: ${{ vars.ECR_REPOSITORY }}
        run: |
          if aws ecr describe-images --repository-name "$ECR_REPOSITORY" --image-ids imageTag="$SHA" >/dev/null 2>&1; then
            echo "exists=true" >> "$GITHUB_OUTPUT"
          else
            echo "exists=false" >> "$GITHUB_OUTPUT"
          fi

      - uses: docker/setup-qemu-action@v4
        if: steps.image.outputs.exists != 'true'

      - uses: docker/setup-buildx-action@v4
        if: steps.image.outputs.exists != 'true'

      - name: Build and push API image (arm64)
        if: steps.image.outputs.exists != 'true'
        uses: docker/build-push-action@v7
        with:
          context: api
          platforms: linux/arm64
          push: true
          tags: ${{ steps.ecr.outputs.registry }}/${{ vars.ECR_REPOSITORY }}:${{ env.SHA }}
          cache-from: type=gha
          cache-to: type=gha,mode=max

      - name: Register task definitions with the new image
        id: taskdefs
        env:
          IMAGE: ${{ steps.ecr.outputs.registry }}/${{ vars.ECR_REPOSITORY }}:${{ env.SHA }}
          PREFIX: ${{ vars.ECS_PREFIX }}
        run: |
          for family in web worker migrate; do
            aws ecs describe-task-definition --task-definition "$PREFIX-$family" --query taskDefinition > current.json
            jq --arg img "$IMAGE" '.containerDefinitions |= map(.image = $img)
              | del(.taskDefinitionArn, .revision, .status, .requiresAttributes, .compatibilities, .registeredAt, .registeredBy)' current.json > next.json
            arn=$(aws ecs register-task-definition --cli-input-json file://next.json --query taskDefinition.taskDefinitionArn --output text)
            echo "${family}=${arn}" >> "$GITHUB_OUTPUT"
          done

      - name: Run migrations and seeders
        env:
          CLUSTER: ${{ vars.ECS_CLUSTER }}
          MIGRATE_TASKDEF: ${{ steps.taskdefs.outputs.migrate }}
          SUBNETS: ${{ vars.SUBNETS }}
          APP_SECURITY_GROUP: ${{ vars.APP_SECURITY_GROUP }}
        run: |
          task=$(aws ecs run-task --cluster "$CLUSTER" --launch-type FARGATE \
            --task-definition "$MIGRATE_TASKDEF" \
            --network-configuration "awsvpcConfiguration={subnets=[$SUBNETS],securityGroups=[$APP_SECURITY_GROUP],assignPublicIp=ENABLED}" \
            --query 'tasks[0].taskArn' --output text)
          aws ecs wait tasks-stopped --cluster "$CLUSTER" --tasks "$task"
          code=$(aws ecs describe-tasks --cluster "$CLUSTER" --tasks "$task" --query 'tasks[0].containers[0].exitCode' --output text)
          echo "migrate exit code: $code"
          test "$code" = "0"

      - name: Roll out web and worker
        env:
          CLUSTER: ${{ vars.ECS_CLUSTER }}
          PREFIX: ${{ vars.ECS_PREFIX }}
          WEB_TASKDEF: ${{ steps.taskdefs.outputs.web }}
          WORKER_TASKDEF: ${{ steps.taskdefs.outputs.worker }}
        run: |
          aws ecs update-service --cluster "$CLUSTER" --service "$PREFIX-web" --task-definition "$WEB_TASKDEF" > /dev/null
          aws ecs update-service --cluster "$CLUSTER" --service "$PREFIX-worker" --task-definition "$WORKER_TASKDEF" > /dev/null
          aws ecs wait services-stable --cluster "$CLUSTER" --services "$PREFIX-web" "$PREFIX-worker"

      # A circuit-breaker rollback leaves a "stable" service on the old revision: check the rollout landed.
      - name: Verify the rollout landed
        env:
          CLUSTER: ${{ vars.ECS_CLUSTER }}
          PREFIX: ${{ vars.ECS_PREFIX }}
          WEB_TASKDEF: ${{ steps.taskdefs.outputs.web }}
          WORKER_TASKDEF: ${{ steps.taskdefs.outputs.worker }}
        run: |
          web_def=$(aws ecs describe-services --cluster "$CLUSTER" --services "$PREFIX-web" --query 'services[0].taskDefinition' --output text)
          web_state=$(aws ecs describe-services --cluster "$CLUSTER" --services "$PREFIX-web" --query 'services[0].deployments[0].rolloutState' --output text)
          worker_def=$(aws ecs describe-services --cluster "$CLUSTER" --services "$PREFIX-worker" --query 'services[0].taskDefinition' --output text)
          echo "web running: $web_def ($web_state)"
          echo "worker running: $worker_def"
          if [ "$web_def" != "$WEB_TASKDEF" ] || [ "$web_state" != "COMPLETED" ] || [ "$worker_def" != "$WORKER_TASKDEF" ]; then
            echo "::error::Rollout did not land (rolled back?). Expected web=$WEB_TASKDEF worker=$WORKER_TASKDEF"
            exit 1
          fi

      - uses: actions/setup-node@v7
        with:
          node-version: 22
          cache: npm
          cache-dependency-path: web/package-lock.json

      - name: Build SPA
        working-directory: web
        env:
          VITE_API_URL: ${{ vars.VITE_API_URL }}
        run: npm ci && npm run build

      - name: Publish SPA
        env:
          BUCKET: ${{ vars.FRONTEND_BUCKET }}
          DISTRIBUTION_ID: ${{ vars.CLOUDFRONT_DISTRIBUTION_ID }}
        run: |
          # Hashed bundles: cache for a year. Old ones are kept so open tabs keep working.
          aws s3 sync web/dist/assets "s3://$BUCKET/assets" --cache-control "public,max-age=31536000,immutable"
          # Everything else (index.html, favicons): always revalidate.
          aws s3 sync web/dist "s3://$BUCKET" --exclude "assets/*" --cache-control "no-cache"
          aws cloudfront create-invalidation --distribution-id "$DISTRIBUTION_ID" --paths "/*" > /dev/null
```

- [ ] **Step 7: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest .github/workflows/deploy.yml .github/workflows/ci.yml
git add infra .github/workflows/deploy.yml .github/workflows/ci.yml && git commit -m "CI/CD: deploy a AWS con OIDC (imagen, migraciones, servicios y SPA)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

Expected: Terraform valid, actionlint prints nothing. Check that each action version exists. The repo already uses `actions/checkout@v7` and `actions/setup-node@v7`; for every `aws-actions/*` and `docker/*` action, run `gh api repos/<owner>/<action>/releases/latest --jq .tag_name`. If a newer major exists, use it after reading its changelog for breaking input changes.

---

### Task 12: Observability module

**Files:**
- Create: `infra/modules/observability/main.tf`, `variables.tf`
- Modify: `infra/envs/prod/main.tf`

- [ ] **Step 1: `infra/modules/observability/variables.tf`**

```hcl
variable "name" {
  type = string
}

variable "alert_email" {
  type = string
}

variable "monthly_budget_usd" {
  type = number
}

variable "alb_arn_suffix" {
  type = string
}

variable "target_group_arn_suffix" {
  type = string
}

variable "cluster_name" {
  type = string
}

variable "worker_service_name" {
  type = string
}

variable "db_instance_id" {
  type = string
}
```

- [ ] **Step 2: `infra/modules/observability/main.tf`**

```hcl
data "aws_caller_identity" "current" {}

data "aws_region" "current" {}

locals {
  trail_name = "${var.name}-trail"
  trail_arn  = "arn:aws:cloudtrail:${data.aws_region.current.region}:${data.aws_caller_identity.current.account_id}:trail/${local.trail_name}"
}

# --- Audit: who changed what in the account ---
resource "aws_s3_bucket" "trail" {
  bucket = "${var.name}-cloudtrail-${data.aws_caller_identity.current.account_id}"
}

resource "aws_s3_bucket_public_access_block" "trail" {
  bucket                  = aws_s3_bucket.trail.id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

resource "aws_s3_bucket_lifecycle_configuration" "trail" {
  bucket = aws_s3_bucket.trail.id
  rule {
    id     = "expire"
    status = "Enabled"
    filter {}
    expiration {
      days = 365
    }
  }
}

data "aws_iam_policy_document" "trail" {
  statement {
    sid       = "AclCheck"
    actions   = ["s3:GetBucketAcl"]
    resources = [aws_s3_bucket.trail.arn]
    principals {
      type        = "Service"
      identifiers = ["cloudtrail.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "aws:SourceArn"
      values   = [local.trail_arn]
    }
  }

  statement {
    sid       = "Write"
    actions   = ["s3:PutObject"]
    resources = ["${aws_s3_bucket.trail.arn}/AWSLogs/${data.aws_caller_identity.current.account_id}/*"]
    principals {
      type        = "Service"
      identifiers = ["cloudtrail.amazonaws.com"]
    }
    condition {
      test     = "StringEquals"
      variable = "s3:x-amz-acl"
      values   = ["bucket-owner-full-control"]
    }
    condition {
      test     = "StringEquals"
      variable = "aws:SourceArn"
      values   = [local.trail_arn]
    }
  }
}

resource "aws_s3_bucket_policy" "trail" {
  bucket = aws_s3_bucket.trail.id
  policy = data.aws_iam_policy_document.trail.json
}

resource "aws_cloudtrail" "main" {
  name                          = local.trail_name
  s3_bucket_name                = aws_s3_bucket.trail.id
  is_multi_region_trail         = true
  include_global_service_events = true
  enable_log_file_validation    = true
  depends_on                    = [aws_s3_bucket_policy.trail]
}

# --- Alerts ---
resource "aws_sns_topic" "alerts" {
  name = "${var.name}-alerts"
}

resource "aws_sns_topic_subscription" "email" {
  topic_arn = aws_sns_topic.alerts.arn
  protocol  = "email"
  endpoint  = var.alert_email
}

resource "aws_cloudwatch_metric_alarm" "api_5xx" {
  alarm_name          = "${var.name}-api-5xx"
  alarm_description   = "API answering 5xx"
  namespace           = "AWS/ApplicationELB"
  metric_name         = "HTTPCode_Target_5XX_Count"
  dimensions          = { LoadBalancer = var.alb_arn_suffix }
  statistic           = "Sum"
  period              = 300
  evaluation_periods  = 1
  threshold           = 10
  comparison_operator = "GreaterThanOrEqualToThreshold"
  treat_missing_data  = "notBreaching"
  alarm_actions       = [aws_sns_topic.alerts.arn]
  ok_actions          = [aws_sns_topic.alerts.arn]
}

resource "aws_cloudwatch_metric_alarm" "api_unhealthy" {
  alarm_name          = "${var.name}-api-unhealthy"
  alarm_description   = "No healthy API task behind the load balancer"
  namespace           = "AWS/ApplicationELB"
  metric_name         = "HealthyHostCount"
  dimensions          = { LoadBalancer = var.alb_arn_suffix, TargetGroup = var.target_group_arn_suffix }
  statistic           = "Minimum"
  period              = 60
  evaluation_periods  = 5
  threshold           = 1
  comparison_operator = "LessThanThreshold"
  treat_missing_data  = "breaching"
  alarm_actions       = [aws_sns_topic.alerts.arn]
  ok_actions          = [aws_sns_topic.alerts.arn]
}

# ECS only reports a service's CPU while a task runs: no data = no worker.
resource "aws_cloudwatch_metric_alarm" "worker_down" {
  alarm_name          = "${var.name}-worker-down"
  alarm_description   = "Queue worker / scheduler task not running (AI jobs, mails and daily alerts stop)"
  namespace           = "AWS/ECS"
  metric_name         = "CPUUtilization"
  dimensions          = { ClusterName = var.cluster_name, ServiceName = var.worker_service_name }
  statistic           = "SampleCount"
  period              = 300
  evaluation_periods  = 2
  threshold           = 1
  comparison_operator = "LessThanThreshold"
  treat_missing_data  = "breaching"
  alarm_actions       = [aws_sns_topic.alerts.arn]
  ok_actions          = [aws_sns_topic.alerts.arn]
}

resource "aws_cloudwatch_metric_alarm" "db_cpu" {
  alarm_name          = "${var.name}-db-cpu"
  namespace           = "AWS/RDS"
  metric_name         = "CPUUtilization"
  dimensions          = { DBInstanceIdentifier = var.db_instance_id }
  statistic           = "Average"
  period              = 300
  evaluation_periods  = 3
  threshold           = 80
  comparison_operator = "GreaterThanThreshold"
  alarm_actions       = [aws_sns_topic.alerts.arn]
  ok_actions          = [aws_sns_topic.alerts.arn]
}

resource "aws_cloudwatch_metric_alarm" "db_storage" {
  alarm_name          = "${var.name}-db-storage"
  namespace           = "AWS/RDS"
  metric_name         = "FreeStorageSpace"
  dimensions          = { DBInstanceIdentifier = var.db_instance_id }
  statistic           = "Minimum"
  period              = 300
  evaluation_periods  = 1
  threshold           = 2147483648
  comparison_operator = "LessThanThreshold"
  alarm_actions       = [aws_sns_topic.alerts.arn]
  ok_actions          = [aws_sns_topic.alerts.arn]
}

# Credits hide the real spend: the budget excludes them.
resource "aws_budgets_budget" "monthly" {
  name         = "${var.name}-monthly"
  budget_type  = "COST"
  limit_amount = tostring(var.monthly_budget_usd)
  limit_unit   = "USD"
  time_unit    = "MONTHLY"

  cost_types {
    include_credit = false
    include_refund = false
  }

  dynamic "notification" {
    for_each = [50, 80, 100]
    content {
      comparison_operator        = "GREATER_THAN"
      threshold                  = notification.value
      threshold_type             = "PERCENTAGE"
      notification_type          = "ACTUAL"
      subscriber_email_addresses = [var.alert_email]
    }
  }
}
```

- [ ] **Step 3: Wire it.** Append to `infra/envs/prod/main.tf`:

```hcl
module "observability" {
  source                  = "../../modules/observability"
  name                    = local.name
  alert_email             = var.alert_email
  monthly_budget_usd      = var.monthly_budget_usd
  alb_arn_suffix          = module.backend.alb_arn_suffix
  target_group_arn_suffix = module.backend.target_group_arn_suffix
  cluster_name            = module.backend.cluster_name
  worker_service_name     = module.backend.worker_service_name
  db_instance_id          = module.database.instance_id
}
```

- [ ] **Step 4: Validate and commit.**

```bash
tf . fmt -recursive && tf envs/prod init -backend=false && tf envs/prod validate
git add infra && git commit -m "Infra: CloudTrail, alarmas y presupuesto mensual

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

`HealthyHostCount` and `worker_down` will alarm while `running = false`. That is expected until Task 14, Step 4.

- [ ] **Step 5: Open the PR.** Push `feature/aws-migration` and open a PR to `develop` with Parts A and B. The body lists the owner steps from Task 0 and says that Part C needs them. Wait for CI (api, web, infra) to be green.

---

## Part C — Go-live (needs Task 0 done and the PR merged to `main`)

### Task 13: First apply

- [ ] **Step 0: Create the protected GitHub environment** (owner, before any apply and before the first merge to `main`, so an unprotected `production` environment never exists).

```bash
gh api -X PUT repos/Aula-Plus/aulaPlus/environments/production -F 'deployment_branch_policy[protected_branches]=false' -F 'deployment_branch_policy[custom_branch_policies]=true'
gh api -X POST repos/Aula-Plus/aulaPlus/environments/production/deployment-branch-policies -f name=main -f type=branch
```

- [ ] **Step 1: Create the state bucket** (owner, with SSO):

```bash
export AWS_PROFILE=aulaplus
terraform -chdir=infra/bootstrap init && terraform -chdir=infra/bootstrap apply
```

Expected output: `state_bucket = "aulaplus-tfstate-<ACCOUNT_ID>"`. `infra/bootstrap/terraform.tfstate` stays local and is gitignored. Back it up somewhere safe; it only describes this one bucket.

- [ ] **Step 2: Initialise prod and create the DNS zone.**

```bash
cp infra/envs/prod/prod.auto.tfvars.example infra/envs/prod/prod.auto.tfvars   # fill alert_email, support_notify_emails
terraform -chdir=infra/envs/prod init -backend-config="bucket=aulaplus-tfstate-<ACCOUNT_ID>"
terraform -chdir=infra/envs/prod apply -target=aws_route53_zone.main
terraform -chdir=infra/envs/prod output name_servers
```

- [ ] **Step 3: Delegate the domain** (owner). At NIC Uruguay, set the four name servers from the previous step for `aulaplus.com.uy`. Check with `dig NS aulaplus.com.uy +short` until they show up; this can take hours.

- [ ] **Step 4: Apply everything.**

```bash
terraform -chdir=infra/envs/prod plan -out tfplan
terraform -chdir=infra/envs/prod apply tfplan
```

Expected: about 90 resources created; the certificates validate once DNS resolves. Then confirm the SNS subscription in the alert email inbox.

- [ ] **Step 4b: Back up APP_KEY offline** (owner). Losing it makes encrypted minors' data unreadable. Store the output in the team password manager; never let Terraform recreate it (`prevent_destroy`), and rotate only through `APP_PREVIOUS_KEYS`.

```bash
aws ssm get-parameter --name /aulaplus/prod/APP_KEY --with-decryption --query Parameter.Value --output text
```

- [ ] **Step 5: Ask SES for production access** (owner). SES console (eu-west-1) → Account dashboard → Request production access → transactional mail: invitations and notifications for school staff. Check that the identity `aulaplus.com.uy` shows **Verified**.

### Task 14: First deploy

- [ ] **Step 1: Set the environment variables** (the environment itself was created in Task 13, Step 0).

```bash
infra/scripts/set-github-vars.sh
```

Expected: `set AWS_DEPLOY_ROLE_ARN` … `set VITE_API_URL` (9 lines).

- [ ] **Step 2: Run the deploy.** `gh workflow run deploy.yml --ref main`, then `gh run watch`. From now on every push to `main` deploys automatically (CI first, same workflow). Expected: image pushed, the migrate task exits 0, services stable with 0 tasks, SPA published.

- [ ] **Step 3: Start the services.** Set `running = true` in `prod.auto.tfvars`, then:

```bash
terraform -chdir=infra/envs/prod apply
```

Note: Terraform never changes the image, because `ignore_changes` covers the task definition.

- [ ] **Step 4: Check health.**

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://api.aulaplus.com.uy/up      # 200
curl -s -o /dev/null -w '%{http_code}\n' https://app.aulaplus.com.uy/grupos  # 200 (SPA shell)
aws ecs describe-services --cluster aulaplus-prod --services aulaplus-prod-web aulaplus-prod-worker --query 'services[].[serviceName,runningCount]' --output text
```

Expected: `200`, `200`, both services `1`. Within 10 minutes, the alarms return to OK in the alert email.

- [ ] **Step 5: Create the first user** (owner, interactive):

```bash
task=$(aws ecs list-tasks --cluster aulaplus-prod --service-name aulaplus-prod-web --query 'taskArns[0]' --output text)
aws ecs execute-command --cluster aulaplus-prod --task "$task" --container web --interactive --command "php artisan app:create-user"
```

- [ ] **Step 6: Smoke test** (owner in the browser, at `https://app.aulaplus.com.uy`):
  1. Log in.
  2. Invite a user; the invitation mail arrives from `no-reply@aulaplus.com.uy`. This needs SES production access, or a recipient verified in the sandbox.
  3. Upload a subject syllabus PDF; it opens through its signed link.
  4. The next day, check that the scheduler ran: `aws logs tail /aulaplus/prod/api --since 1d --filter-pattern scheduler`.
  5. Once `bedrock_model` is set (model-testing track), generate a class proposal and run `php artisan app:ai-check` through ECS Exec.

### Task 15: Cutover cleanup

**Files:**
- Delete: `api/railway.json`, `web/vercel.json`

- [ ] **Step 1: Remove the old configs.**

```bash
git switch develop && git pull && git switch -c chore/remove-railway-vercel
git rm api/railway.json web/vercel.json
git commit -m "Quitar configuración de Railway y Vercel (producción en AWS)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

Push and open a PR to `develop`.

- [ ] **Step 2: Delete the old hosting** (owner, after confirming AWS works). Ask the owner in chat before each deletion; these are irreversible.
  - Railway project `selfless-quietude`, in the Railway dashboard → Settings → Delete project. This removes the US-hosted Postgres volume.
  - Vercel projects `aula-plus` and `aula-plus-mbzd` → Settings → Delete.

- [ ] **Step 3: Record the decision.** Update the memory note on deployment (Vercel/Railway → AWS eu-west-1). If a ClickUp task exists for the migration, mark it complete only once merged and nothing is pending (team rule).
