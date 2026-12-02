output "identity_arn" {
  value = aws_sesv2_email_identity.domain.arn
}

output "from_address" {
  value = "no-reply@${var.domain}"
}
