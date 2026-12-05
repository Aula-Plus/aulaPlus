#!/usr/bin/env bash
# Uploads landing/ to the landing bucket and refreshes CloudFront.
# Run from the repo root with credentials for the prod account, e.g.:
#   AWS_PROFILE=aulaplus infra/scripts/deploy-landing.sh
set -euo pipefail

domain="aulaplus.com.uy"
account="$(aws sts get-caller-identity --query Account --output text)"
bucket="aulaplus-landing-web-${account}"
distribution="$(aws cloudfront list-distributions --output text \
  --query "DistributionList.Items[?contains(Aliases.Items || \`[]\`, '${domain}')].Id | [0]")"

if [[ -z "$distribution" || "$distribution" == "None" ]]; then
  echo "No CloudFront distribution serves ${domain}; apply module.landing first." >&2
  exit 1
fi

# Pages change often; fonts never do (versioned by weight, replaced only by name).
aws s3 sync landing/ "s3://${bucket}/" --delete --exclude "fonts/*" \
  --cache-control "public, max-age=300"
aws s3 sync landing/fonts/ "s3://${bucket}/fonts/" --delete \
  --cache-control "public, max-age=31536000, immutable"

aws cloudfront create-invalidation --distribution-id "$distribution" --paths "/*" \
  --query Invalidation.Id --output text
echo "Deployed to https://${domain}/"
