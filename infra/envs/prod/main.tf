locals {
  name       = "aulaplus-prod"
  ssm_prefix = "aulaplus/prod"
  app_domain = "app.${var.domain}"
  api_domain = "api.${var.domain}"
}

resource "aws_route53_zone" "main" {
  name = var.domain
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
