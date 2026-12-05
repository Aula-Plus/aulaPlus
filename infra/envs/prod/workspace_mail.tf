# Staff mailboxes (felipe@, aws@ …) are hosted on Zoho Mail. This is separate
# from the app's outgoing mail, which goes through SES on mail.<domain> (modules/mail).
#
# The Zoho organization lives in Zoho's US data center, so no student data may
# be sent by email: it is shared only inside Aula+.
#
# Moving to another provider later means changing only the records below.

# Route 53 holds one TXT record set per name, so every apex TXT value goes here.
resource "aws_route53_record" "apex_txt" {
  zone_id = aws_route53_zone.main.zone_id
  name    = var.domain
  type    = "TXT"
  ttl     = 300
  records = [
    "zoho-verification=zb56406963.zmverify.zoho.com",
    "v=spf1 include:zohomail.com ~all",
  ]
}

resource "aws_route53_record" "apex_mx" {
  zone_id = aws_route53_zone.main.zone_id
  name    = var.domain
  type    = "MX"
  ttl     = 300
  records = [
    "10 mx.zoho.com",
    "20 mx2.zoho.com",
    "50 mx3.zoho.com",
  ]
}

# DKIM public key Zoho signs outgoing staff mail with (selector "zmail").
resource "aws_route53_record" "zoho_dkim" {
  zone_id = aws_route53_zone.main.zone_id
  name    = "zmail._domainkey.${var.domain}"
  type    = "TXT"
  ttl     = 300
  records = [
    "v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDat+jmKRj3KqonRv6w39AiK2+Hf+n15buNqsP6PHR45zGLfLENceQUny2M6DPIAhp+Qf5vF4WZVJabrHeZHm+Hek9xHgMtLI+HSuupOnEvY6ERtefJ+x344f4uUyx/u57Thm+HdpIxfIo2hzCYDTpAws7Rj+S2+Se9wDGHvnUW+wIDAQAB",
  ]
}
