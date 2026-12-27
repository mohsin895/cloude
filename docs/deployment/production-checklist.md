# Production environment checklist

Work through this in order. Every line is a gate: do not go live with an unchecked line unless the risk is accepted in writing by the owner. Status column shows what was **verified during Phase 19** versus what only the operator can do on the real host.

| # | Item | How to check | Verified in build env |
|---|---|---|---|
| **Host** | | | |
| 1 | Ubuntu 24.04 LTS, 4 vCPU / 8 GB RAM minimum for the single-host stack (more for monitoring), 100 GB SSD | `nproc; free -h; df -h` | no (needs the host) |
| 2 | `deploy/scripts/provision-host.sh` run: firewall allows 22/80/443 only, fail2ban, unattended upgrades, Docker | `ufw status` | script syntax only |
| 3 | SSH key login only, root login and password login off | `sshd -T | grep -E 'permitroot|passwordauth'` | no |
| 4 | Time sync on (billing and MFA depend on it) | `timedatectl` | no |
| **DNS and TLS** | | | |
| 5 | A/AAAA records for the web host and the API host point at the server (or the CDN/WAF) | `dig +short` | no |
| 6 | Certificates issued for both hosts (see deployment guide §4), renewal container running | `docker compose logs certbot` | no |
| 7 | HTTP redirects to HTTPS; HSTS present; TLS 1.2+ only | `curl -sI http://…`, `testssl.sh` | config reviewed, nginx -t NOT run |
| 8 | Optional WAF/CDN in front; `infra/edge/cloudflare-waf.json` imported; origin locked with `ORIGIN_AUTH_SECRET` | `infra/edge/verify-edge.sh` | no |
| **Secrets and configuration** | | | |
| 9 | `deploy/env/*.env` created from the examples, mode 600, not in git | `ls -l deploy/env` | n/a |
| 10 | `APP_KEY` generated once and stored in **two** offline places (it decrypts MFA secrets and provider credentials) | — | no |
| 11 | `APP_ENV=production`, `APP_DEBUG=false`, `PAYMENTS_SANDBOX=false`, `NELSIS_DEMO_DATA=false` | API refuses to boot with the sandbox on in production | yes (tests) |
| 12 | `STAFF_MFA_REQUIRED=true`; staff IP allow-list set if staff have fixed addresses | admin → Security center | yes (tests) |
| 13 | Database, Redis, backup passphrase are long random values, different per environment | — | no |
| 14 | Same `NELSIS_SITE_KEY`/`WEBSITE_REVALIDATE_SECRET`/`ORIGIN_AUTH_SECRET` in api.env and web.env | smoke test passes catalog pages | no |
| **Database** | | | |
| 15 | `php artisan migrate --force` completes on an empty database | deploy.sh does it | yes (fresh migrate on PostgreSQL 16, see QA report) |
| 16 | First super-admin created with `php artisan nelsis:staff:create … --role=super-admin`; MFA enrolled at first sign-in | — | yes (command used by e2e) |
| 17 | `IntegrationCatalogSeeder` run (provider directory). **No demo seeder in production.** | admin → Provider directory | yes |
| 18 | WAL archiving on, archive age alert armed | Grafana "WAL archive age" | config only |
| 19 | Backup job scheduled; last backup < 6 h old; **restore-verify has passed on this host** | `deploy/scripts/restore-verify.sh` | restore drill passed on the build DB; not on the production host |
| 20 | Off-site copy of backups in object-locked storage | — | no |
| **Application** | | | |
| 21 | `api`, `web`, `nginx`, `horizon`, `scheduler`, `postgres`, `redis` healthy | `docker compose ps` | no |
| 22 | Horizon supervising every queue: `docker compose exec horizon php artisan horizon:status` says running. The `/horizon` dashboard is gated by the `system.horizon` staff permission but the shipped nginx does **not** route it (the API host serves `/api/` and `/up` only); add a `location /horizon` for the staff network if you want it | `horizon:status` | no |
| 23 | Scheduler running: `schedule:work` container up; billing run appears in logs hourly | logs | schedule list reviewed |
| 24 | File storage on S3-compatible private bucket with versioning; invoice prefix object-locked | — | no |
| 25 | Outbound e-mail works (send a password reset to a mailbox you control) | — | no |
| **Providers (each one separately, sandbox first)** | | | |
| 26 | Each payment gateway: sandbox credentials entered, "Test connection" passes, a sandbox payment verified server-side, **then** live credentials with an explicit switch | admin → Payment methods | adapters tested against fakes only |
| 27 | Registrar, hosting panel, Proxmox, mailbox platform: credentials in Integration Center, test connection passes, one real low-value operation done | admin → Integration center | fakes only |
| 28 | Webhook endpoints registered at each provider with the signing secret from the console | — | no |
| **Observability** | | | |
| 29 | Monitoring stack up; dashboard "NELSIS CLOUD operations" loads; alert e-mail test sent | — | config validated, not run |
| 30 | Probes cover web, API `/up`, API `/api/v1/health` | Prometheus targets | no |
| 31 | Log search works for `service="api"` and shows JSON lines | Grafana Explore | no |
| **Security** | | | |
| 32 | Security headers present on web responses; no `X-Powered-By` | `e2e/tests/security-headers.spec.ts` or curl | yes (Playwright) |
| 33 | Admin console only on the staff network/VPN if feasible | — | no |
| 34 | Dependency audit of PHP packages with a committed `composer.lock` | CI `security.yml` | **no** (lock file absent, Packagist unreachable in the build env) |
| 35 | Penetration test by a third party before taking real card/bank payments | — | **not done** |
| **Launch** | | | |
| 36 | Rollback tested once on staging: `rollback.sh <previous tag>` | — | script syntax only |
| 37 | Incident roles named; tabletop exercise held | `docs/operations/incident-response-guide.md` | no |
| 38 | Status page content and support mailbox ready | admin → Service status | yes (features tested) |

- [ ] `docker compose run --rm api php artisan nelsis:preflight --strict` prints no FAIL and no unexplained WARN.
