# NELSIS CLOUD: Cloudflare zone configuration as code.
# NOT applied or validated in the build environment (no Terraform, no Cloudflare account). Run, in this order:
#   terraform init && terraform validate && terraform plan     # read the plan
#   terraform apply
# Managed ruleset ids below are Cloudflare's published ids; confirm them in Security > WAF > Managed rules before apply.
# Plan limits differ (Free allows fewer rate-limit rules and shorter periods): if apply is refused, lower `login_rate_period`
# or remove the rule and set it in the dashboard instead.
terraform {
  required_version = ">= 1.5"
  required_providers {
    cloudflare = { source = "cloudflare/cloudflare", version = "~> 4.40" }
  }
}

provider "cloudflare" {
  api_token = var.cloudflare_api_token # create a token limited to this zone: Zone Settings, DNS, Firewall Services, Transform Rules, Cache Rules, Config Rules (Edit)
}

# ---------------------------------------------------------------- DNS (proxied = orange cloud)
resource "cloudflare_record" "web" {
  zone_id = var.zone_id
  name    = var.web_host
  type    = "A"
  content = var.origin_ip
  proxied = true
  ttl     = 1
  comment = "NELSIS CLOUD website, portal, admin"
}

resource "cloudflare_record" "api" {
  zone_id = var.zone_id
  name    = var.api_host
  type    = "A"
  content = var.origin_ip
  proxied = true
  ttl     = 1
  comment = "NELSIS CLOUD API"
}
# Mail (MX, mail.* A records, DKIM, SPF) must stay DNS-only (grey cloud). They are not managed here.

# ---------------------------------------------------------------- zone settings
resource "cloudflare_zone_settings_override" "zone" {
  zone_id = var.zone_id
  settings {
    ssl                      = "strict" # Full (strict): Cloudflare validates the origin certificate
    always_use_https         = "on"
    automatic_https_rewrites = "on"
    min_tls_version          = "1.2"
    tls_1_3                  = "on"
    http3                    = "on"
    brotli                   = "on"
    browser_check            = "on"
    security_level           = "medium"
    challenge_ttl            = 1800
    opportunistic_encryption = "on"
    email_obfuscation        = "off" # would rewrite page content and break hydration
    rocket_loader            = "off" # breaks Next.js
    security_header {
      enabled            = true
      max_age            = 31536000
      include_subdomains = true
      preload            = false
      nosniff            = true
    }
  }
}

# ---------------------------------------------------------------- origin lock header (pairs with ORIGIN_AUTH_SECRET)
resource "cloudflare_ruleset" "origin_lock" {
  zone_id = var.zone_id
  name    = "NELSIS origin lock header"
  kind    = "zone"
  phase   = "http_request_late_transform"
  rules {
    action      = "rewrite"
    expression  = "true"
    description = "Add X-Origin-Auth so nginx and the API accept the request"
    enabled     = true
    action_parameters {
      headers {
        name      = "X-Origin-Auth"
        operation = "set"
        value     = var.origin_auth_secret
      }
    }
  }
}

# ---------------------------------------------------------------- managed WAF rules (start in log mode, then block)
resource "cloudflare_ruleset" "managed_waf" {
  zone_id = var.zone_id
  name    = "NELSIS managed WAF"
  kind    = "zone"
  phase   = "http_request_firewall_managed"
  rules {
    action      = var.waf_mode # "log" first week, then "block"
    expression  = "true"
    description = "Cloudflare Managed Ruleset"
    enabled     = true
    action_parameters {
      id = "efb7b8c949ac4650a09736fc376e9aee"
    }
  }
  rules {
    action      = "execute"
    expression  = "true"
    description = "Cloudflare OWASP Core Ruleset (paranoia 2, threshold: medium)"
    enabled     = true
    action_parameters {
      id = "4814384a9e5d4991b9815dcfc25d2f1f"
      overrides {
        categories {
          category = "paranoia-level-3"
          enabled  = false
        }
        categories {
          category = "paranoia-level-4"
          enabled  = false
        }
      }
    }
  }
}

# ---------------------------------------------------------------- custom firewall rules
resource "cloudflare_ruleset" "custom" {
  zone_id = var.zone_id
  name    = "NELSIS custom rules"
  kind    = "zone"
  phase   = "http_request_firewall_custom"

  # Payment gateway, registrar and provider callbacks come from shared addresses and carry signatures the application checks.
  rules {
    action      = "skip"
    expression  = "(http.request.uri.path contains \"/webhooks/\") or (starts_with(http.request.uri.path, \"/api/v1/payments/notifications/\")) or (starts_with(http.request.uri.path, \"/api/v1/integrations/inbound/\"))"
    description = "Let signed provider callbacks through the remaining custom rules"
    enabled     = true
    action_parameters {
      ruleset = "current"
    }
  }
  rules {
    action      = "block"
    expression  = "(http.request.uri.path contains \"/.env\") or (http.request.uri.path contains \"/.git\") or (http.request.uri.path contains \"/vendor/\") or (http.request.uri.path contains \"/storage/\") or (http.request.uri.path contains \"/.aws\") or (http.request.uri.path contains \"wp-admin\") or (http.request.uri.path contains \"phpmyadmin\")"
    description = "Probes for secrets and software we do not run"
    enabled     = true
  }
  rules {
    action      = "block"
    expression  = "not http.request.method in {\"GET\" \"HEAD\" \"POST\" \"PUT\" \"PATCH\" \"DELETE\" \"OPTIONS\"}"
    description = "Unusual HTTP methods"
    enabled     = true
  }
  rules {
    action      = "managed_challenge"
    expression  = "(starts_with(http.request.uri.path, \"/admin\") or starts_with(http.request.uri.path, \"/api/v1/staff/\")) and not ip.src in {${var.staff_networks}}"
    description = "Staff console from outside the office/VPN networks"
    enabled     = var.staff_networks != ""
  }
  rules {
    action      = "managed_challenge"
    expression  = "(http.request.uri.path in {\"/login\" \"/register\" \"/forgot-password\" \"/checkout\"} and http.request.method eq \"POST\") and cf.threat_score gt 14"
    description = "Challenge risky clients on sign-in, sign-up and checkout"
    enabled     = true
  }
  rules {
    action      = "block"
    expression  = "(http.user_agent eq \"\") or (lower(http.user_agent) contains \"sqlmap\") or (lower(http.user_agent) contains \"nikto\") or (lower(http.user_agent) contains \"masscan\") or (lower(http.user_agent) contains \"nmap\")"
    description = "Empty user agents and well-known attack scanners"
    enabled     = true
  }
}

# ---------------------------------------------------------------- rate limiting
resource "cloudflare_ruleset" "rate_limits" {
  zone_id = var.zone_id
  name    = "NELSIS rate limits"
  kind    = "zone"
  phase   = "http_ratelimit"
  rules {
    action      = "block"
    expression  = "starts_with(http.request.uri.path, \"/api/auth/\") or starts_with(http.request.uri.path, \"/api/v1/auth/\") or starts_with(http.request.uri.path, \"/api/v1/staff/auth/\") or (http.request.uri.path in {\"/login\" \"/admin/login\"} and http.request.method eq \"POST\")"
    description = "Sign-in, password reset and MFA endpoints"
    enabled     = true
    ratelimit {
      characteristics     = ["ip.src", "cf.colo.id"]
      period              = var.login_rate_period
      requests_per_period = var.login_rate_requests
      mitigation_timeout  = var.login_rate_period
    }
  }
}

# ---------------------------------------------------------------- cache: never cache private areas
resource "cloudflare_ruleset" "cache" {
  zone_id = var.zone_id
  name    = "NELSIS cache"
  kind    = "zone"
  phase   = "http_request_cache_settings"
  rules {
    action      = "set_cache_settings"
    expression  = "starts_with(http.request.uri.path, \"/account\") or starts_with(http.request.uri.path, \"/admin\") or starts_with(http.request.uri.path, \"/api/auth\") or starts_with(http.request.uri.path, \"/api/v1/staff\") or starts_with(http.request.uri.path, \"/api/v1/organizations\") or starts_with(http.request.uri.path, \"/checkout\") or starts_with(http.request.uri.path, \"/login\")"
    description = "Private pages and authenticated API: always bypass"
    enabled     = true
    action_parameters {
      cache = false
    }
  }
  rules {
    action      = "set_cache_settings"
    expression  = "starts_with(http.request.uri.path, \"/_next/static/\")"
    description = "Immutable build assets"
    enabled     = true
    action_parameters {
      cache = true
      edge_ttl {
        mode    = "override_origin"
        default = 31536000
      }
    }
  }
}

# ---------------------------------------------------------------- no browser integrity challenge for signed server-to-server callbacks
resource "cloudflare_ruleset" "config" {
  zone_id = var.zone_id
  name    = "NELSIS config for callbacks"
  kind    = "zone"
  phase   = "http_config_settings"
  rules {
    action      = "set_config"
    expression  = "(http.request.uri.path contains \"/webhooks/\") or starts_with(http.request.uri.path, \"/api/v1/payments/notifications/\") or starts_with(http.request.uri.path, \"/api/v1/integrations/inbound/\")"
    description = "Provider callbacks cannot solve challenges"
    enabled     = true
    action_parameters {
      security_level = "essentially_off"
      bic            = false
    }
  }
}
