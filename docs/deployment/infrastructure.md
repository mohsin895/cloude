# Infrastructure configuration reference

Where each setting lives. Nothing here contains a secret.

| Concern | File | Notes |
|---|---|---|
| API image (PHP 8.3-fpm-alpine, pdo_pgsql, redis, intl, bcmath, opcache, pcntl) | `deploy/docker/api.Dockerfile`, `php.ini`, `php-fpm.conf` | OPcache without timestamp validation (immutable images), PHP errors to stderr, `pm.max_children=24` sized for a 1 GB limit |
| Web image (Next.js standalone) | `deploy/docker/web.Dockerfile`, `apps/web/next.config.ts` (`NELSIS_STANDALONE=1`) | The web build needs a reachable, migrated API (catalog pages are rendered from it) |
| nginx image and config | `deploy/docker/nginx/` | TLS 1.2/1.3, HSTS, rate limits (auth 10/min, API 20/s, site 30/s), JSON access log, dotfile/backup-file deny, 32 MB upload cap, internal `:8080` listener for the BFF. Edge-locked variant for use behind a WAF: `infra/edge/nginx.conf` |
| Stack | `deploy/docker-compose.prod.yml` | networks: `backend` (internal, no internet), `edge`, `egress` (api/horizon/scheduler only, for provider calls). Postgres and Redis publish no ports |
| Environment templates | `deploy/env/*.env.example` | copy, fill, `chmod 600`, never commit |
| Monitoring and logging | `deploy/docker-compose.monitoring.yml`, `deploy/monitoring/*` | see `docs/operations/monitoring.md` |
| Backups | `deploy/scripts/{backup,basebackup,restore-verify}.sh`, cron from `provision-host.sh` | see `docs/operations/database-recovery.md` |
| Deploy / rollback | `deploy/scripts/{deploy,rollback}.sh` | forward-only migrations |
| CI/CD | `.github/workflows/{api,security,deploy}.yml` | production deploy needs the GitHub `production` environment with required reviewers |
| WAF / DDoS | `infra/edge/cloudflare-waf.json`, `docs/security/waf-ddos.md` | rules written, never applied to a live zone in this build |

## Sizing (starting point, to be replaced with measurements)

Measured on the 2-core build machine with `php -S` (4 workers) and no cache: 49–119 requests/s per endpoint at 32 connections, median latency 263–672 ms (Phase 18 load test, `docs/security/security-and-performance-report.md`; re-run in Phase 19, see the QA report). That is **not** a capacity statement for production. Run the load scripts against staging on the real hardware.

| Component | Starting size |
|---|---|
| Host | 4 vCPU, 8 GB RAM, 100 GB NVMe |
| PostgreSQL | `shared_buffers` 2 GB, `max_connections` 100; pooled through PHP-FPM (24 children) and Horizon workers |
| Redis | 512 MB, `noeviction` so a full Redis fails loudly instead of dropping queued jobs |

## Ports

Only 80 and 443 are open to the internet. Everything else is on Docker networks.
