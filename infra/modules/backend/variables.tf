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
