# NELSIS CLOUD: launch guide for the developer

This archive is the complete project: website, customer portal, admin console, API, database migrations, tests, production deployment package, Cloudflare setup, and documentation. Read this page first, then follow the steps in order. Read **"What is not verified"** before you promise a launch date.

## Folder map

| Folder | What it is |
|---|---|
| `apps/api` | Laravel 12 API (PHP 8.3, PostgreSQL, Redis, Horizon). `app/Modules/*` = business modules |
| `apps/web` | Next.js 16 website, customer portal (`/account`), admin console (`/admin`) |
| `packages/ui` | Shared design system (brand colours come from the logo) |
| `deploy/` | **Production package**: Docker images, nginx, compose files, env templates, deploy / rollback / backup scripts, monitoring |
| `infra/cloudflare/terraform` | Cloudflare rules as code. `infra/edge` = WAF spec and the edge checker script |
| `docs/` | Everything else: `cloudflare/`, `deployment/`, `operations/`, `security/`, `integration/`, `manuals/`, `qa/`, `api/` (OpenAPI) |
| `e2e` | Browser tests (Playwright) |
| `scripts` | Security scans, DR drill, doc generators |
| `docker`, `docker-compose.yml` | Local development helpers only; not for production |

## Launch in 10 steps

1. **Server.** One Linux server (Ubuntu 24.04, 4 CPU, 8 GB RAM, 80 GB disk is a sensible start), a static public IPv4, and a domain you control. Script `deploy/scripts/provision-host.sh` installs Docker and basic hardening (read it before running it).
2. **Cloudflare.** Do `docs/cloudflare/CLOUDFLARE-SETUP.md`, steps 1 to 6 (DNS, SSL Full strict, origin certificate into `deploy/certs/`, origin secret, firewall lock). Rules (step 7) can come after the first successful boot.
3. **Dependency lock (required).** On a computer with internet: `cd apps/api && composer update --no-dev --prefer-dist && composer audit`, and commit `composer.lock`. Fix anything `composer audit` reports. This archive has no lock file because the build sandbox could not reach Packagist.
4. **Git and images.** Put the project in a GitHub repository. The workflow `.github/workflows/deploy.yml` builds the three images (api, web, nginx), scans them, and pushes them to GitHub Container Registry. Set repository variable `PUBLIC_SITE_URL` (for example `https://www.yourdomain.com`). The first build is the first time these images are built: expect to fix small things.
5. **Environment files.** In `deploy/env/` copy each `*.env.example` to the same name without `.example` and fill every value. Replace every `__PLACEHOLDER__`. Generate secrets with `openssl rand -hex 32`. The same value goes in `stack.env`, `api.env` and `web.env` for `ORIGIN_AUTH_SECRET`, and the `*_SITE_KEY` / revalidate secrets must match as the comments say. **Never commit these files.**
6. **Preflight.** `docker compose -f deploy/docker-compose.prod.yml --env-file deploy/env/stack.env run --rm api php artisan nelsis:preflight --strict` must print no FAIL. It lists development leftovers (example secrets, http URL, log mailer, and so on). The API will refuse to serve until the FAIL lines are fixed.
7. **First deploy.** On the server: `cd deploy && ./scripts/deploy.sh <image-tag>` (tag printed by the workflow, the first 12 characters of the commit). It backs up, runs preflight, migrates the database, switches containers, smoke-tests, and rolls back by itself if the smoke test fails. Without a registry: build the images on the server and run `SKIP_PULL=1 ./scripts/deploy.sh <tag>`.
8. **First staff account.** `docker compose -f deploy/docker-compose.prod.yml --env-file deploy/env/stack.env run --rm api php artisan nelsis:staff:create you@yourdomain.com --name="Your Name"` (it asks for the password; staff must enrol two-factor sign-in on first login). Sign in at `/admin/login`.
9. **Business setup in the admin console (no code):** company and billing entity (legal name, tax number, currencies), tax rates, payment gateways (start with the sandbox credentials of each provider and complete one test payment each), hosting servers / compute provider accounts / registrar / mail servers, product catalogue and prices, support departments, email provider. Nothing is pre-filled with real prices: demo data is development-only.
10. **Go-live checks.** Work through `docs/deployment/production-checklist.md` item by item, run `infra/edge/verify-edge.sh https://www.yourdomain.com https://SERVER_IP`, switch the Cloudflare WAF from Log to Block after a week (guide step 8), schedule backups and a **restore test** (`docs/operations/database-recovery.md`), and start monitoring (`deploy/docker-compose.monitoring.yml`).

## Daily commands

```
Deploy a new version     deploy/scripts/deploy.sh <tag>
Roll back                deploy/scripts/rollback.sh <previous-tag>
Backup now               deploy/scripts/backup.sh manual-$(date +%F)
Restore test             deploy/scripts/restore-verify.sh
Logs                     docker compose -f deploy/docker-compose.prod.yml --env-file deploy/env/stack.env logs -f api
Update Cloudflare ranges deploy/scripts/update-cloudflare-ips.sh   (quarterly), then redeploy nginx
```

## Run the tests (developer machine)

```
cd apps/api && composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && vendor/bin/pest          # about 20 minutes, needs PostgreSQL + Redis
cd ../web && npm install && npx vitest run && npx tsc --noEmit
bash e2e/run.sh                                 # browser suite, about 6 minutes
```

## What is not verified (be honest with the business)

Read `docs/integration/module-matrix.md` and `docs/integration/remaining-limitations.md`. In short:

- **No real provider has ever been called.** Payment gateways (SSLCommerz, aamarPay, shurjoPay, Stripe, PayPal), DNSimple registrar, cPanel/Plesk/DirectAdmin, Proxmox/Hetzner/SolusVM/Virtualizor, Mailcow/Postmark, the AI provider. They work against test doubles built from each provider's documentation. Each needs sandbox credentials, then one real test, before customers use it. Until then the admin console shows them as not configured and orders fall back to manual fulfilment.
- **The Docker images, nginx configuration and Cloudflare rules have never been built or run** (the build environment had no container engine or Cloudflare account). Expect a first-deploy debugging session on a staging server before production.
- No penetration test; PHP dependency audit pending (step 3); backups restored only on a test copy; load capacity untested on real hardware.
- Production readiness is **not declared**; see `docs/integration/final-report.md`.

## Security rules for whoever runs it

Keep `deploy/env/*.env`, `deploy/certs/*`, Terraform state and the Cloudflare token out of git, email and chat. Keep staff two-factor on. Do not set `PAYMENTS_SANDBOX=true`, `APP_DEBUG=true` or `NELSIS_DEMO_DATA=true` in production (the application refuses to serve if you do). Restrict SSH to your own address. Review Cloudflare Security > Events and the admin Security Center weekly. Incident steps: `docs/operations/incident-response-guide.md`.
