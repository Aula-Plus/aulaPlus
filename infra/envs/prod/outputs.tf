output "name_servers" {
  description = "Delegate the domain to these at NIC Uruguay."
  value       = aws_route53_zone.main.name_servers
}
