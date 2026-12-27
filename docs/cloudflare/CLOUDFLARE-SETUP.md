# Cloudflare setup for NELSIS CLOUD

**Status: the files in this repository are written and the application side is tested; nothing has been applied to a real Cloudflare account.** Follow this guide in order, run `infra/edge/verify-edge.sh` at the end, and do not tell anyone the site is protected until that script passes against the live domain.

What Cloudflare gives you here: DDoS absorption, a web application firewall, bot and rate limiting, free TLS to visitors, caching of static files, and a way to hide your server's address. What it does not do: fix bugs in the application (those are covered by the application's own protections), or protect a server whose real address is already known and reachable (hence step 6, the origin lock).

## What is already wired in the code

| Piece | Where |
|---|---|
| nginx trusts the visitor address only from Cloudflare's published ranges (`CF-Connecting-IP`) | `deploy/docker/nginx/snippets/cloudflare-ips.conf` |
| nginx refuses any request that lacks the secret header `X-Origin-Auth` (so direct hits on the server IP get 403); unknown host names get no certificate | `deploy/docker/nginx/nginx.conf` |
| The API also checks the same secret and takes the visitor address from `CF-Connecting-IP` | `OriginGuard` middleware, `ORIGIN_AUTH_SECRET`, `EDGE_CLIENT_IP_HEADER` |
| `X-Forwarded-For` is overwritten, never appended, so a visitor cannot choose the address the app rate-limits | `deploy/docker/nginx/snippets/proxy-web.conf` |
| Origin certificate paths come from `deploy/certs/` (Cloudflare Origin CA) | `docker-compose.prod.yml` |
| Rules as code (DNS, SSL, WAF, rate limits, cache, header) | `infra/cloudflare/terraform/` |
| Black-box checker | `infra/edge/verify-edge.sh` |

## Step 1. Add the domain to Cloudflare

1. Create a Cloudflare account (turn on two-factor sign-in at once; protect it like the bank account, because whoever controls it controls your site).
2. Add your domain, choose a plan (Free works for the basics; Pro adds more rate-limit rules, a longer rate-limit window and better managed rules).
3. At your domain registrar, change the nameservers to the two Cloudflare gives you. Wait until Cloudflare shows the zone as Active.

## Step 2. DNS

Create these records and click the cloud so it is **orange (Proxied)**:

| Type | Name | Content | Proxy |
|---|---|---|---|
| A | `www` (and `@` if you want the bare domain) | server public IPv4 | **Proxied** |
| A | `api` | server public IPv4 | **Proxied** |
| MX / mail A / SPF / DKIM / DMARC records | as your mail system requires | | **DNS only (grey)**; mail cannot go through the proxy |

Never publish another DNS record that points at the server's IP (for example `ftp.`, `direct.`, `old.`), or the address leaks. If the IP has ever been public, ask your hosting provider for a new IP before launch.

## Step 3. SSL/TLS

- SSL/TLS > Overview > encryption mode: **Full (strict)**. Never "Flexible" (it sends traffic to your server unencrypted).
- Edge Certificates: Always Use HTTPS **on**; Minimum TLS Version **1.2**; TLS 1.3 **on**; Automatic HTTPS Rewrites **on**; HSTS **enable** (max-age 12 months, include subdomains; leave preload off until you are sure every subdomain serves HTTPS).

## Step 4. Create the origin secret

On your machine: `openssl rand -hex 32`. Put the same value in three places: `deploy/env/stack.env` (`ORIGIN_AUTH_SECRET`), `deploy/env/api.env` and `deploy/env/web.env`. Letters and digits only. Keep it out of chat, tickets and git.

## Step 5. Origin certificate (so "Full (strict)" works)

1. Cloudflare > SSL/TLS > Origin Server > Create Certificate. List `www.yourdomain.com`, `api.yourdomain.com`, `yourdomain.com`; 15 years; RSA.
2. Save the certificate as `deploy/certs/origin.pem` and the private key as `deploy/certs/origin.key` on the server (`chmod 600`). The key is shown only once. Do not commit either file (the folder has a `.gitignore`).
3. This certificate is trusted by Cloudflare only, which is what you want while the orange cloud is on. Using Let's Encrypt instead is possible: set `WEB_CERT`, `WEB_KEY`, `API_CERT`, `API_KEY` in `stack.env` to the Let's Encrypt paths.

## Step 6. Lock the server to Cloudflare (most important step)

1. Cloud firewall / `ufw` on the server: allow ports 80 and 443 **only from Cloudflare's ranges** (https://www.cloudflare.com/ips), allow SSH only from your own address or a VPN, deny the rest. Example for `ufw`: for each range in the two lists, `ufw allow from <range> to any port 443 proto tcp`; then `ufw default deny incoming`.
2. The header lock is already in nginx. It is switched on by `ORIGIN_AUTH_SECRET`; deploy, then test: `curl -k https://SERVER_IP/ -H 'Host: www.yourdomain.com'` must answer **403** or fail to connect.
3. Optional, stronger: Authenticated Origin Pulls (SSL/TLS > Origin Server) makes Cloudflare present a client certificate that nginx can require (`ssl_client_certificate`, `ssl_verify_client on`). Add it only after the rest works.
4. Refresh the range list every quarter: `deploy/scripts/update-cloudflare-ips.sh` (needs internet access to cloudflare.com), review the diff, redeploy nginx.

## Step 7. Apply the rules

Choose one route.

**A. Terraform (repeatable).** In `infra/cloudflare/terraform/`: create `terraform.tfvars` with `cloudflare_api_token`, `zone_id`, `web_host`, `api_host`, `origin_ip`, `origin_auth_secret`, optionally `staff_networks`. Create the API token under My Profile > API Tokens with edit rights for this zone only. Then `terraform init`, `terraform validate`, `terraform plan`, read it, `terraform apply`. State contains the origin secret: keep it in an encrypted remote backend. Plan limits can reject some rules (rate limiting on the Free plan is more limited); set that rule in the dashboard if so.

**B. Dashboard (by hand).** Follow `infra/edge/cloudflare-waf.json`; the same rules in order:
1. Rules > Transform Rules > Modify Request Header: set `X-Origin-Auth` = the secret, for all requests.
2. Security > WAF > Managed rules: deploy the **Cloudflare Managed Ruleset** and **OWASP Core Ruleset**. Set action to **Log** for the first week.
3. Security > WAF > Custom rules, in this order: (a) Skip rule for `/webhooks/`, `/api/v1/payments/notifications/`, `/api/v1/integrations/inbound/` (provider callbacks cannot solve challenges; the application checks their signatures); (b) block paths `/.env`, `/.git`, `/vendor/`, `/storage/`; (c) block unusual methods; (d) managed challenge for `/admin` and `/api/v1/staff/` outside your office/VPN addresses; (e) block empty or scanner user agents.
4. Security > WAF > Rate limiting: sign-in, password reset and two-factor paths, 20 requests per minute per IP, block for one minute (shorter window if your plan requires).
5. Security > Bots: turn on **Bot Fight Mode** (or Super Bot Fight Mode on Pro). Exclude callbacks with rule (a) above.
6. Caching > Cache Rules: bypass `/account`, `/admin`, `/api/auth`, `/api/v1/staff`, `/api/v1/organizations`, `/checkout`, `/login`; cache `/_next/static/` for a year.
7. Speed: turn off Rocket Loader and Email Address Obfuscation (they break the Next.js page).
8. Security > Settings: Security Level **Medium**, Browser Integrity Check **on**.

## Step 8. After one week in Log mode

Open Security > Events. Look for legitimate traffic that the managed rules flagged (checkout, the admin console, a payment gateway return, the registrar and control-panel callbacks). Add targeted exceptions for those, then switch the managed rulesets from Log to **Block** one ruleset at a time, checking Events after each.

## Step 9. Verify

```
infra/edge/verify-edge.sh https://www.yourdomain.com https://SERVER_IP
```
It checks security headers, that `/.env` and `/storage/` are not served, that HTTP redirects to HTTPS, and that the server address does not answer directly. Then do three hand checks: (1) `curl -k https://SERVER_IP -H 'Host: www.yourdomain.com'` is refused; (2) a test payment on the sandbox gateway still completes (callbacks pass); (3) try 30 wrong sign-ins quickly from one address and confirm you are blocked, while a second address is not.

## Things that commonly go wrong

- **Redirect loop after launch:** the SSL mode is Flexible. Use Full (strict).
- **525/526 error:** the origin certificate is missing, expired, or does not list the host name.
- **Everyone appears to have one IP / limits hit everyone:** nginx is not receiving `CF-Connecting-IP` from Cloudflare ranges (refresh the range list), or the DNS record is grey instead of orange.
- **Payment returns or webhooks blocked:** check Security > Events for the callback path; the skip rule in step 7 must come first.
- **403 on everything after deploy:** `ORIGIN_AUTH_SECRET` differs between the Cloudflare header, `stack.env`, `api.env` or `web.env`.
- **Changed the server IP:** update the DNS A records and the firewall; keep the old IP closed.

## Limits you should know

Cloudflare cannot see inside end-to-end encrypted payment-provider pages, cannot stop an attacker who has stolen a valid staff password (that is what mandatory staff MFA and the staff IP list are for), and does not replace patching. Review Security > Events weekly.
