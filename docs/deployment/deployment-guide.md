# Deployment guide

Target: one Ubuntu 24.04 host running Docker Compose (`deploy/docker-compose.prod.yml`). The same images run on several hosts behind a load balancer if you move PostgreSQL and Redis to managed services (§9).

> **Status:** the Dockerfiles, compose files, nginx config, scripts and workflow were written and syntax-checked in Phase 19 (`docker compose config` passes, shell `bash -n` passes, YAML and JSON parse). They were **not built or started** here because the build environment has no Docker daemon, so the first deployment on a staging host is the real test. Do that before production.

## 1. What runs

| Container | Image | Role |
|---|---|---|
| `nginx` | `nginx` (+ API `public/`) | TLS, HTTP→HTTPS, rate limits, routes `www` to Next.js and `api` to PHP-FPM; internal listener `:8080` for the Next.js server |
| `web` | `web` | Next.js standalone server: website, customer portal, admin console, same-origin BFF |
| `api` | `api` | PHP-FPM serving Laravel |
| `horizon` | `api` | Queue workers (`php artisan horizon`) |
| `scheduler` | `api` | `php artisan schedule:work`; every job is `onOneServer()` |
| `postgres` | `postgres:16-alpine` | primary database, WAL archive on |
| `redis` | `redis:7-alpine` | queues, cache, sessions, locks; AOF on; `noeviction` |
| `certbot` | `certbot/certbot` | certificate renewal every 12 h |

Optional: `docker-compose.monitoring.yml` adds Prometheus, Alertmanager, blackbox, node, cAdvisor, Postgres and Redis exporters, Loki, Promtail and Grafana.

## 2. Prepare the host

```bash
sudo bash deploy/scripts/provision-host.sh        # review it first
sudo git clone <repo> /opt/nelsis && cd /opt/nelsis/deploy
cp env/stack.env.example env/stack.env
for f in api web postgres redis; do cp env/$f.env.example env/$f.env; chmod 600 env/$f.env; done
# edit every file; replace every __PLACEHOLDER__
```

Generate secrets with `openssl rand -base64 36`. Generate `APP_KEY` with `docker run --rm ghcr.io/<org>/api:<tag> php artisan key:generate --show`.

## 3. First deploy

1. CI builds and pushes the images (`.github/workflows/deploy.yml`) and prints the tag (first 12 characters of the commit).
2. `deploy/scripts/deploy.sh <tag>` on the host. It pulls, takes an encrypted backup, runs `migrate --force`, caches config/routes, switches containers, restarts Horizon gracefully and runs a smoke test against `/up`, `/api/v1/health` and the home page. On a failed smoke test it rolls the application back to the previous tag.
3. Create the first administrator: `docker compose -f deploy/docker-compose.prod.yml exec api php artisan nelsis:staff:create you@example.com --name="Your Name" --role=super-admin`. MFA is enrolled at first sign-in.
4. Seed the provider directory once: `… exec api php artisan db:seed --force --class=IntegrationCatalogSeeder`.

## 4. HTTPS certificates

First issue needs nginx not to require the certificate. Use a temporary standalone issue, then let the `certbot` container renew:

```bash
docker compose -f deploy/docker-compose.prod.yml run --rm -p 80:80 --entrypoint certbot certbot certonly --standalone \
  --cert-name web -d www.example.com --agree-tos -m ops@example.com
docker compose -f deploy/docker-compose.prod.yml run --rm -p 80:80 --entrypoint certbot certbot certonly --standalone \
  --cert-name api -d api.example.com --agree-tos -m ops@example.com
```

Renewal uses the webroot challenge served by nginx on port 80. nginx reloads certificates only on restart: add a weekly `docker compose exec nginx nginx -s reload` cron line (or a certbot deploy hook). Behind a CDN that terminates TLS, use an origin certificate instead and keep `ORIGIN_AUTH_SECRET` set.

## 5. Migrations: forward only

The deploy script never runs `migrate:rollback`. Rules for every migration: (1) add columns/tables first and deploy; (2) switch code; (3) remove old columns in a later release. A release is then always safe to roll back at the application level. A destructive or large-table migration needs a rehearsal against a restored copy of production first (`restore-verify.sh` shows how).

## 6. Rollback

| Situation | Action |
|---|---|
| Bad release, no schema problem | `deploy/scripts/rollback.sh <previous-tag>` (about a minute) |
| Bad release that also migrated | Roll back the application (migrations are backward compatible by rule). If the old code cannot run on the new schema, fix forward with a hot-fix tag. |
| Data damaged by a release | Database point-in-time recovery: `docs/operations/database-recovery.md`. Needs an incident commander's decision because it loses data after the recovery point. |

Image tags are immutable (commit hashes), so rolling back is pulling an older tag. Keep at least the last 10 tags in the registry.

## 7. Queue workers and scheduler

Horizon supervises queues; deploys call `horizon:terminate` so workers finish current jobs and restart on the new code. The scheduler container runs `schedule:work`; do not also add a cron `schedule:run`. Provider calls (provisioning, registrar, payment reconciliation) are idempotent and retried by their own commands; a stopped scheduler delays billing, reminders and provisioning but loses nothing.

## 8. Storage

`FILESYSTEM_DISK=private_s3` for tickets, KYC, invoice PDFs. The `storage` volume only holds framework cache, sessions-less temp files and logs-to-stderr. Back up the bucket by versioning plus cross-region replication.

## 9. Scaling out later

* Move PostgreSQL to a managed service or a primary plus replica (`DB_READ_HOST` is supported by the application for reports); keep WAL archiving or the provider's PITR.
* Run several `api`/`web` replicas behind a load balancer; sessions are in Redis, so no stickiness is needed; `onOneServer()` uses Redis locks for the scheduler.
* Put the CDN/WAF in front (see `docs/security/waf-ddos.md`).

## 10. CI/CD summary

`api.yml` (every push): Pint, Larastan, Pest, Playwright. `security.yml`: secret scan, dependency audit. `deploy.yml` (main/tags): builds images with a migrated throw-away API, Trivy scans (fails on fixable HIGH/CRITICAL), runs `nginx -t` on the built image, pushes, and deploys through the `production` environment, which must have required reviewers configured in GitHub, so nothing reaches production without a human approval.
