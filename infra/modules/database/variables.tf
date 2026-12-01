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
