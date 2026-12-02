variable "name" {
  type = string
}

variable "github_repository" {
  type = string
}

variable "ecr_repository_arn" {
  type = string
}

variable "cluster_arn" {
  type = string
}

variable "task_family_prefix" {
  type = string
}

variable "pass_role_arns" {
  type = list(string)
}

variable "frontend_bucket_arn" {
  type = string
}

variable "distribution_arn" {
  type = string
}
