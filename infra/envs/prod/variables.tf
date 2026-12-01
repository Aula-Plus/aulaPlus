variable "domain" {
  type    = string
  default = "aulaplus.com.uy"
}

variable "github_repository" {
  type    = string
  default = "Aula-Plus/aulaPlus"
}

variable "alert_email" {
  description = "Receives alarms and budget alerts (set in prod.auto.tfvars, not committed)."
  type        = string
}

variable "support_notify_emails" {
  description = "Comma-separated emails for «Ayuda y sugerencias» (SUPPORT_NOTIFY_EMAILS)."
  type        = string
  default     = ""
}

variable "bedrock_model" {
  description = "EU inference profile id (eu.*). Empty keeps AI features off (503)."
  type        = string
  default     = ""
}

variable "running" {
  description = "false = services exist with 0 tasks (before the first image is pushed)."
  type        = bool
  default     = false
}

variable "monthly_budget_usd" {
  type    = number
  default = 150
}
