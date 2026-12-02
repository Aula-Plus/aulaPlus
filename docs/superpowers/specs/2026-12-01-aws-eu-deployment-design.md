# Production deployment on AWS Ireland (eu-west-1) — design

**Date:** 2026-12-01
**Status:** Approved (brainstorming) — pending implementation plan
**Branch:** `feature/aws-migration`

## Problem

Aula+ is meant to be deployed on Vercel (SPA) + Railway (API + Postgres). An
inspection on 2026-12-01 found:

- **Railway** (project `selfless-quietude`): one service built from
  `api/Dockerfile` (branch `main`) + a Postgres with a volume, both in
  **US West (California)**. The trial expired and both services are offline. The
  API service has **no environment variables** (no `APP_KEY`, no DB connection)
  and no public domain. Only test data exists.
- **No queue worker and no scheduler** have ever run in production. AI and PDF
  extraction jobs (`api/app/Jobs/*`), queued mail notifications and the four
  daily alert commands (`api/routes/console.php`) would never execute.
- **Vercel**: two projects (`aula-plus`, `aula-plus-mbzd`) on `*.vercel.app`,
  only env var `VITE_API_URL`.
- No mail provider, no S3/R2 bucket, no Sentry are configured.

Uruguay's data-protection authority (URCDP) treats the EU as an adequate
destination for international transfers; the US is not. The product stores
sensitive data about minors (clinical reports, accommodations). Everything —
compute, database, files, mail, AI inference — must run in the EU.

This is therefore a **first real production deployment**, not a data migration.

## Decisions (from brainstorming)

- **Cloud/region:** AWS `eu-west-1` (Ireland) for everything regional. The
  Bedrock config already targets `eu-west-1`; the EU inference profile (`eu.*`)
  may route requests to other EU regions, never outside the EU.
- **Compute:** ECS on Fargate (ARM64/Graviton) + RDS PostgreSQL. Chosen over
  EC2+RDS (~US$35/mo, but an OS to patch and a single box) and Lightsail (no
  IAM roles → long-lived AWS keys on the server). Fargate costs more
  (~US$80–90/mo) but removes server maintenance; the team has a US$5,000 AWS
  credit code.
- **Domain:** `aulaplus.com.uy` (to be registered at NIC Uruguay by the owner;
  NS delegated to Route 53).
  - `app.aulaplus.com.uy` → CloudFront + private S3: static SPA. No request or
    response body carrying personal data passes through CloudFront edges. The
    session cookie (opaque, encrypted) and `XSRF-TOKEN` are set on
    `SESSION_DOMAIN=.aulaplus.com.uy`, so browsers also send them to `app.`:
    TLS for those requests terminates at the edge, but CloudFront neither
    forwards cookies to the origin (CachingOptimized) nor logs them (logging
    off).
  - `api.aulaplus.com.uy` → public ALB in Ireland. TLS for every request
    carrying personal data terminates in the EU (not at a CloudFront edge in
    South America/US).
  - Both hosts are same-site (`aulaplus.com.uy`; `com.uy` is a public suffix),
    so Sanctum cookie auth works with the existing CORS + `withCredentials`
    setup.
- **AI:** Amazon Bedrock with EU inference profiles only
  (`AI_PROVIDER=bedrock`). Model choice (Haiku 5.5 vs Sonnet 5.5) is a separate
  track (report "IA en Aula+: qué probamos y cómo", 2026-11-28); this design only
  provides IAM access to `eu.*` Anthropic models.
- **Infrastructure as code:** Terraform in `infra/`, state in S3 (eu-west-1)
  with native S3 locking. Reasons: `terraform plan` is reviewable in PRs like
  code; modules make adding staging later a copy of one env folder (CLAUDE.md
  rule 9); language-neutral for a PHP + TS repo.
- **Environments:** production only for now. Terraform is structured as
  `infra/modules/*` + `infra/envs/prod/` so `envs/staging/` can be added later.
- **No Redis:** the code uses the database for queue, cache and sessions; no
  `Redis::`, `Cache::lock`, tags or `ShouldBeUnique` usage exists.

## Architecture

```
                  Route 53 (aulaplus.com.uy)
                 /                          \
 app.aulaplus.com.uy                    api.aulaplus.com.uy
 CloudFront (global edge, static only)  ALB (eu-west-1, ACM cert, HTTPS only)
   └─ S3 private bucket (OAC)              └─ ECS service "web" (Fargate)
      + CloudFront Function                    nginx + php-fpm, /up health
        (SPA route → /index.html)
                                           ECS service "worker" (Fargate, 1 task)
                                             ├─ container queue:work
                                             └─ container schedule:work
                                                     │
          ┌──────────────────────┬───────────────────┼───────────────┐
     RDS PostgreSQL         S3 files bucket     SES (eu-west-1)   Bedrock (eu.*)
     (private subnets)      (private, SSE)      DKIM on domain    IAM role, SigV4
```

### Network

- VPC `10.0.0.0/16`, two AZs. Public subnets for ALB and Fargate tasks; private
  (isolated) subnets for RDS.
- **No NAT gateway** (saves ~US$35/mo). Tasks get a public IP for egress
  (ECR, Bedrock, SES, SSM); their security group only accepts inbound from the
  ALB security group on port 8080.
- S3 **gateway** VPC endpoint (free) so S3 traffic stays inside AWS.
- RDS security group accepts 5432 only from the task security group.

### Compute (ECS Fargate, ARM64)

| Service | Size | Count | Command |
|---|---|---|---|
| `web` | 0.5 vCPU / 1 GB | 1 (scale by hand when needed) | image default (nginx + php-fpm, port 8080) |
| `worker` | 0.5 vCPU / 1 GB (shared by 2 containers) | exactly 1 | `queue:work` + `schedule:work` |
| `migrate` (task definition only, no service) | 0.5 vCPU / 1 GB | one-off per deploy | `migrate --force && db:seed --force` |

- `worker` runs `php artisan queue:work --sleep=3 --max-time=3600` (job-level
  `$timeout` values — up to 960 s for `GenerateAIProposalJob` — stay in charge;
  `DB_QUEUE_RETRY_AFTER` stays 1000 > 960). Not on Fargate Spot: an
  interruption would kill multi-minute AI jobs a teacher is waiting for.
  Both worker containers have an ECS restart policy: when `queue:work` exits
  on `--max-time` (or `--memory`) only that container restarts, instead of the
  whole task — scheduler included — stopping every hour.
- `schedule:work` runs in the single `worker` task, so the four daily commands
  never run twice. Scaling the worker beyond 1 requires adding `onOneServer()`
  first (out of scope).
- Rolling deploys on `web` (min healthy 100 %, max 200 %), ALB health check
  `/up`. The `worker` deploys stop-then-start (min healthy 0 %, max 100 %) so
  two schedulers never overlap; a deploy during a running AI job may fail that
  one generation (stop timeout 120 s).
- Terraform owns task definitions (env, secrets, sizes); CI only swaps the image
  on the latest revision of each family. A Terraform env change reaches the
  running tasks on the next deploy.
- Logs: `LOG_CHANNEL=stderr` → CloudWatch Logs (awslogs driver), retention
  90 days.

### Database (RDS PostgreSQL)

- Latest RDS-supported PostgreSQL major, `db.t4g.micro`, 20 GB gp3 with
  storage autoscaling, single-AZ (Multi-AZ later).
- Encrypted at rest (KMS), `rds.force_ssl=1`, app uses `DB_SSLMODE=require`.
- Automated backups 14 days (point-in-time restore), deletion protection on,
  final snapshot on destroy, not publicly accessible.
- Master password generated by Terraform (`random_password`) and stored in SSM
  Parameter Store (SecureString). Not RDS-managed Secrets Manager: its default
  7-day rotation would break running tasks, which read the password at start.
  The password is in Terraform state (private, encrypted state bucket).

### Files (S3)

- One private bucket for all three disks (`syllabi`, `reports`, `materials`):
  the code shares `AWS_BUCKET` across them (`api/config/filesystems.php`).
- Block Public Access on, SSE-S3 encryption, versioning on, lifecycle to expire
  noncurrent versions after 30 days, TLS-only bucket policy.
- App uses existing 5-minute `temporaryUrl` links; no bucket CORS needed
  (opened as navigations, not XHR).
- Env: `AWS_DEFAULT_REGION=eu-west-1`, `AWS_USE_PATH_STYLE_ENDPOINT=false`, no
  `AWS_ENDPOINT`, **no `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`** — Laravel
  falls back to the SDK default chain (ECS task role) when they are empty.
- `SYLLABUS_DISK=s3`, `REPORT_DISK=s3`, `MATERIAL_DISK=s3`.

### Frontend (S3 + CloudFront)

- Static SPA only (no bodies with personal data; the session-cookie identifier
  reaches the edge but is neither forwarded nor logged, see Domain).
- Private bucket, CloudFront Origin Access Control, certificate for
  `app.aulaplus.com.uy` issued by ACM in `us-east-1` (CloudFront requirement;
  the certificate holds no data).
- CloudFront Function on viewer-request rewrites paths without a file extension
  to `/index.html` (replaces `web/vercel.json` rewrites; avoids distribution-wide
  error-page hacks).
- `index.html` no-cache; hashed assets long cache.
- Security response headers policy (HSTS, `X-Content-Type-Options`,
  `Referrer-Policy`, frame-deny).
- Build with `VITE_API_URL=https://api.aulaplus.com.uy`.

### Identity, secrets and permissions

- **Task role** (app): S3 read/write on the files bucket only; `ses:SendEmail`
  / `SendRawEmail` from the verified domain; `bedrock:InvokeModel` (and
  `InvokeModelWithResponseStream`) on `eu.*` inference profiles for Anthropic
  models and their underlying EU foundation models.
- **Execution role**: pull from ECR, write logs, read the app's SSM parameters
  and the RDS secret.
- Secrets in SSM Parameter Store SecureString (`/aulaplus/prod/*`): `APP_KEY`
  (generated by Terraform) and `DB_PASSWORD`. Injected via task-definition
  `secrets`. Never in the repo, never in GitHub.
- **No long-lived AWS keys anywhere** (app, CI, laptops).

### Mail (SES)

- Domain identity `aulaplus.com.uy` with Easy DKIM + custom MAIL FROM, records
  in Route 53. `MAIL_MAILER=ses`, `MAIL_FROM_ADDRESS=no-reply@aulaplus.com.uy`.
- Request SES production access (new accounts start in the sandbox).

### AI (Bedrock)

- Owner enables Anthropic model access in the Bedrock console (use-case form).
- `AI_PROVIDER=bedrock`, `BEDROCK_AUTH=iam`, `BEDROCK_REGION=eu-west-1`,
  `BEDROCK_MODEL=eu.…` (chosen by the model-testing track; while empty, AI
  features answer 503 as today).

### CI/CD (GitHub Actions)

- GitHub OIDC provider + deploy role restricted to `repo:Aula-Plus/aulaPlus`
  on `refs/heads/main`. No AWS keys in GitHub secrets.
- New workflow `deploy.yml`, triggered when `ci.yml` succeeds on `main`:
  1. Build `api/` image for `linux/arm64`, push to ECR (tag = commit SHA,
     immutable tags, scan on push).
  2. Run a one-off ECS task with the new image: `php artisan migrate --force`
     then `php artisan db:seed --force` (seeders are idempotent and
     production-safe per `DatabaseSeeder`). Fail the deploy if it fails.
  3. Register new task definitions and update `web` and `worker`; wait for
     stability.
  4. Build `web/` with the production `VITE_API_URL`, `aws s3 sync` to the
     frontend bucket, invalidate `/index.html`.
- Terraform is applied manually by the owner (`terraform plan` reviewed in the
  PR, `apply` from their laptop with SSO) — not from CI, for now.

### Observability and guardrails

- CloudTrail (management events, one trail, logs to an S3 bucket in eu-west-1).
- CloudWatch alarms → SNS email: ALB 5xx rate, unhealthy `web` targets, `worker`
  task count < 1, RDS CPU / free storage.
- AWS Budgets: monthly alert at 50 / 80 / 100 % of a set amount (credits hide
  real spend).
- CloudFront standard logging off (no personal data there anyway).

## Required application changes

1. **Trusted proxies** (`api/bootstrap/app.php`): trust the VPC CIDR (from env
   `TRUSTED_PROXIES`) for `X-Forwarded-For/Proto/Port`. Without it every request
   appears to come from the ALB: the login throttle (6/min by IP) and the guest
   limiter (60/min by IP) become global across all users, and URLs are generated
   as `http`.
2. **Bedrock via IAM role** (`api/app/Services/AI/AiClient.php`,
   `api/app/Support/AiProvider.php`): with `BEDROCK_AUTH=iam`, sign
   requests with SigV4 using the AWS SDK default credential chain (task role),
   selected explicitly by `BEDROCK_AUTH=iam` (default `api_key`);
   `AiProvider::isConfigured()` accepts that mode. Keep the bearer-key mode for
   local use. Coordinate with the AI track (Laravel AI SDK migration) — if that
   lands first and supports role credentials, this change is dropped.
3. **Migrations out of container boot** (`api/Dockerfile`): default
   `AUTORUN_LARAVEL_MIGRATION=false`; migrations run in the deploy step above.
   Set explicit `PHP_UPLOAD_MAX_FILE_SIZE` / `PHP_POST_MAX_SIZE` ≥ 25 MB
   (materials allow 20 MB) and verify the base image's nginx body limit.
   Build for `linux/arm64`.
4. **`.dockerignore`**: exclude `storage/logs/*`, `bootstrap/cache/*.php`.
5. **Production env documentation** (`api/.env.example`, `README.md`,
   `docs/ARCHITECTURE.md` "Hosting" row): replace Railway/Render/Neon/R2
   mentions; document `LOG_CHANNEL=stderr`, `SESSION_SECURE_COOKIE=true`,
   `SESSION_DOMAIN=.aulaplus.com.uy`, `SANCTUM_STATEFUL_DOMAINS=app.aulaplus.com.uy`,
   `FRONTEND_URL=https://app.aulaplus.com.uy`, `DB_SSLMODE=require`,
   `MAIL_MAILER=ses`, S3 values above, `TRUSTED_PROXIES`.
6. Remove `api/railway.json` and `web/vercel.json` after cutover.

Each change gets Pest coverage where it is code (proxy trust → throttle keyed by
real client IP; SigV4 mode → signed request shape with a faked credential
provider; `isConfigured()` matrix).

## Production environment values (non-secret)

`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.aulaplus.com.uy`,
`FRONTEND_URL=https://app.aulaplus.com.uy`, `SESSION_DRIVER=database`,
`CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `LOG_LEVEL=info`,
`SCHOOL_TIMEZONE=America/Montevideo`, plus those in change 5.

## Owner-only steps (cannot be done by Claude)

1. Register `aulaplus.com.uy` at NIC Uruguay; later point its NS to Route 53.
2. Create the AWS account, enable root MFA, redeem the US$5,000 credit code
   (check expiry and whether it covers Bedrock third-party models), create an
   IAM Identity Center admin user.
3. Install AWS CLI + Terraform locally, `aws sso login`.
4. Enable Anthropic model access in Bedrock; request SES production access.
5. After first deploy: run `php artisan app:create-user` via ECS Exec
   (interactive TTY) to create the first real user.
6. Approve the cutover deletions (Railway project, both Vercel projects).

## Estimated cost (eu-west-1, on-demand, before credits, excluding AI)

| Item | US$/mo |
|---|---|
| ALB (+ LCUs) | ~20 |
| Fargate ARM: web 0.5/1 + worker 0.5/1 | ~29 |
| Public IPv4 (2 ALB + 2 tasks) | ~15 |
| RDS db.t4g.micro + 20 GB gp3 | ~16 |
| CloudWatch, ECR, Route 53, S3, SES, CloudFront | ~5–10 |
| **Total** | **~80–90** |

Bedrock usage comes on top (AI report: ~US$6/mo Haiku, ~US$108–130/mo Sonnet at
the reference scenario).

## Cutover

No real data exists, so no data migration. Order: owner steps 1–4 → Terraform
apply → app changes merged to `develop` then `main` → first deploy → smoke test
(login, upload a PDF, receive an invitation mail, run an AI proposal, check the
daily schedule ran) → owner approves deleting the Railway project (US data) and
both Vercel projects.

## Out of scope

Staging environment, Multi-AZ RDS, WAF, Sentry (would need EU region), the
model-testing track, AI response streaming, `onOneServer()` for scaling the
worker, Terraform in CI. Pre-existing issue noted for a separate fix: the
judgment-preview SPA poll stops after ~120 s while its job may run 320 s
(`web/src/features/official-scales/JudgmentPreviewCard.tsx:7,10`). CI runs PHP
8.4 while the image is 8.3.36 — worth aligning separately.

## Open items

- Lawyer confirmation that EU-wide Bedrock inference routing (not only Ireland)
  is sufficient (already open in the AI report).
- List CloudFront (AWS) as a processor in the privacy policy: the session
  cookie reaches the edges (not forwarded, not logged). Removing that residual
  exposure would need host-only session cookies plus an XSRF token endpoint
  (app change, deferred).
