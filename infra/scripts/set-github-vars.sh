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
