locals {
  name       = "aulaplus-prod"
  ssm_prefix = "aulaplus/prod"
  app_domain = "app.${var.domain}"
  api_domain = "api.${var.domain}"
}

resource "aws_route53_zone" "main" {
  name = var.domain

  lifecycle {
    prevent_destroy = true
  }
}

module "network" {
  source = "../../modules/network"
  name   = local.name
}

module "database" {
  source               = "../../modules/database"
  name                 = local.name
  ssm_prefix           = local.ssm_prefix
  private_subnet_ids   = module.network.private_subnet_ids
  db_security_group_id = module.network.db_security_group_id
}

module "storage" {
  source = "../../modules/storage"
  name   = local.name
}

module "mail" {
  source  = "../../modules/mail"
  domain  = var.domain
  zone_id = aws_route53_zone.main.zone_id
}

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

# Public landing page on the apex (aulaplus.com.uy), separate from the app on
# app.<domain>. Same static-site setup as the SPA: private bucket + CloudFront.
# Files come from landing/ (infra/scripts/deploy-landing.sh).
module "landing" {
  source     = "../../modules/frontend"
  name       = "aulaplus-landing"
  app_domain = var.domain
  zone_id    = aws_route53_zone.main.zone_id
  providers = {
    aws           = aws
    aws.us_east_1 = aws.us_east_1
  }
}
