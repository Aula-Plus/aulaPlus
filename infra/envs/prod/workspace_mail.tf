# Staff mailboxes (felipe@, aws@ …) are hosted on Zoho Mail. This is separate
# from the app's outgoing mail, which goes through SES on mail.<domain> (modules/mail).
#
# The Zoho organization lives in Zoho's US data center, so no student data may
# be sent by email: it is shared only inside Aula+.
#
# Route 53 holds one TXT record set per name, so every apex TXT value (Zoho
# verification now, the SPF record later) goes in this list.
resource "aws_route53_record" "apex_txt" {
  zone_id = aws_route53_zone.main.zone_id
  name    = var.domain
  type    = "TXT"
  ttl     = 300
  records = [
    "zoho-verification=zb56406963.zmverify.zoho.com",
  ]
}
