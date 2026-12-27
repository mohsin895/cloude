# WAF and DDoS protection integration

**Status: configuration and a checker are provided. Nothing here has been applied to, or tested against, a live edge account.** Do not describe the site as protected until `infra/edge/verify-edge.sh` passes against the real hostname.
> Cloudflare: the setup that matches the deployment package is `docs/cloudflare/CLOUDFLARE-SETUP.md` (steps, Terraform, verification).


## Responsibilities

| Layer | Handled by | In this repository |
|---|---|---|
| Volumetric DDoS (L3/L4) | the edge/CDN provider's network | nothing to build; choose a provider with always-on mitigation |
| HTTP flood (L7), bots, known exploits | edge WAF with managed rules + custom rules | `infra/edge/cloudflare-waf.json` (declarative spec: managed rulesets, custom rules, rate limits, cache rules, origin lock). Written for Cloudflare's rule model; adapt for another provider |
| Origin protection | firewall allows only edge IP ranges; nginx `real_ip` restores the client IP | `infra/edge/nginx.conf` (not syntax-checked: nginx is not installed here) |
| Application limits | Laravel rate limiters in Redis | tested (`HardeningTest`, named limiters) |
| Cache | edge honours `Cache-Control` from `PublicCache` | tested for ETag/304 and for never caching auth or writes |

## Trusting the client IP

The API only reads the client IP header named in `EDGE_CLIENT_IP_HEADER` when the request carries the origin secret (`ORIGIN_AUTH_SECRET`) that only the edge adds. `OriginGuard` rejects requests without it once the secret is set (it is off while the variable is empty, so it ships safely everywhere). Tested in `HardeningTest`. Set both in production; without them the rate limiter sees the proxy's IP.

## Verify (`infra/edge/verify-edge.sh <host>`)

Black-box checks: the security headers are present, no `X-Powered-By` or server version, `/.env` and `/storage/` are not served, plain HTTP redirects to HTTPS, and (when an origin address is given) the origin answers 403 to requests that bypass the edge. It does not test rate limits or the WAF rules themselves: do that with a load test from outside (rollout step 6). `bash -n` passes; it has not been run against a real edge.

## Rollout order

1. Put the site behind the edge in *log only* mode for managed rules; read a week of logs for false positives (checkout, payment-gateway webhooks and registrar/provider callbacks are the likely ones; allow-list their source ranges by path).
2. Switch rules to block, one ruleset at a time. 3. Enable rate limits. 4. Lock the origin. 5. Run `verify-edge.sh`. 6. Load-test from outside to confirm limits trigger.
