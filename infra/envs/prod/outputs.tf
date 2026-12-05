output "name_servers" {
  description = "Delegate the domain to these at NIC Uruguay."
  value       = aws_route53_zone.main.name_servers
}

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

output "landing_bucket" {
  value = module.landing.bucket_name
}

output "landing_distribution_id" {
  value = module.landing.distribution_id
}
