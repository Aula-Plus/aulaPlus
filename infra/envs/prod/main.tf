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
