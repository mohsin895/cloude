variable "cloudflare_api_token" {
  type      = string
  sensitive = true
}
variable "zone_id" {
  type        = string
  description = "Cloudflare zone id of your domain (Overview page, right column)"
}
variable "web_host" {
  type        = string
  description = "Host for the website, e.g. www (or @ for the apex)"
}
variable "api_host" {
  type        = string
  description = "Host for the API, e.g. api"
}
variable "origin_ip" {
  type        = string
  description = "Public IPv4 address of the production server"
}
variable "origin_auth_secret" {
  type        = string
  sensitive   = true
  description = "Same value as ORIGIN_AUTH_SECRET in deploy/env/stack.env. Stored in Terraform state: use an encrypted remote backend."
}
variable "waf_mode" {
  type        = string
  default     = "log"
  description = "log for the first week (read Security > Events for false positives), then block"
  validation {
    condition     = contains(["log", "block", "managed_challenge"], var.waf_mode)
    error_message = "waf_mode must be log, block or managed_challenge."
  }
}
variable "staff_networks" {
  type        = string
  default     = ""
  description = "Office/VPN addresses allowed to reach /admin without a challenge, as quoted CIDRs separated by spaces, e.g. \"203.0.113.0/24\" \"198.51.100.7\". Empty disables the rule."
}
variable "login_rate_period" {
  type    = number
  default = 60
}
variable "login_rate_requests" {
  type    = number
  default = 20
}
