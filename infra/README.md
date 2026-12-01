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

## APP_KEY

`ReportDocument` pages and `AuditLog.details` are stored with Laravel's
`encrypted:array` cast, so losing or regenerating `APP_KEY` makes minors' data
unreadable.

- After the first apply, back the key up offline (the team password manager):
  `aws ssm get-parameter --name /aulaplus/prod/APP_KEY --with-decryption --query Parameter.Value --output text`
- Never let Terraform recreate it (`random_bytes.app_key` and the SSM parameter
  have `prevent_destroy`).
- Rotation goes through Laravel's `APP_PREVIOUS_KEYS` (old key listed there, new
  one in `APP_KEY`), never by replacing the resource.
