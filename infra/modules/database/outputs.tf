output "host" {
  value = aws_db_instance.this.address
}

output "port" {
  value = aws_db_instance.this.port
}

output "name" {
  value = aws_db_instance.this.db_name
}

output "username" {
  value = aws_db_instance.this.username
}

output "password_parameter_arn" {
  value = aws_ssm_parameter.db_password.arn
}

output "instance_id" {
  value = aws_db_instance.this.identifier
}
