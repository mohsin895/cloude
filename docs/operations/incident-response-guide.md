# Incident response guide (operations)

This is the short operational layer. The roles, severities, containment playbooks per scenario, evidence handling and notification duties are in **`docs/security/incident-response.md`**: read it first. It has **not been rehearsed**; hold the tabletop before launch.

## Site down {#site-down}

1. Check which probe fails (dashboard top row). `www` only, `api` only, or both?
2. `docker compose -f deploy/docker-compose.prod.yml ps` and `logs --tail=100 <service>`.
3. Common causes and fixes:
   * **nginx fails at start:** certificate missing/expired → re-issue (deployment guide §4). Config error → `nginx -t` in the container.
   * **web unhealthy:** bad release → `deploy/scripts/rollback.sh <previous-tag>`.
   * **api 500s:** `{service="api"}` errors in Loki; database or Redis down (readiness probe says which).
   * **postgres down:** disk full → free space, `docker compose up -d postgres`; corruption → `docs/operations/database-recovery.md`.
   * **redis down:** `docker compose up -d redis`; queues resume. Sessions in Redis are lost if AOF was lost: users sign in again.
4. Post on the **Service status** page (admin → Service status) once customers could notice. Updates every 30 minutes for SEV1.

## Payments look wrong

* A gateway turns red in Payment methods → it is removed from checkout automatically after repeated failed health checks and returns on recovery; confirm at the provider's status page. Orders stay open and unpaid; nothing is activated on a browser redirect.
* Customer paid but order not active → admin → Payments → find by reference; run reconcile (`php artisan nelsis:payments:reconcile`); never mark paid by hand without the provider's confirmation.
* Duplicate callbacks are safe by design (idempotent); repeated ones in the log are not an incident.

## Provisioning stuck

Admin → Provisioning queue. Each row shows the provider call, the last answer and the next retry. Fix the provider (credentials, capacity), then use **Retry**. Do not re-create the order. For domains, registrar confirmation is the only truth; do not tell a customer a domain is registered before it shows as registered.

## Backups failing

`WalArchiveStalled` or a failed `backup.sh` is SEV2: the RPO is no longer met. Check disk, the `wal-archive` volume and the cron log; run `backup.sh manual` and `restore-verify.sh` by hand.

## Compromise suspected

Follow `docs/security/incident-response.md` §4 (credential leak, staff account, customer data, payment manipulation). First moves: disable the affected integration or staff account in the console (immediate), preserve logs, rotate secrets, tell the incident commander.

## After every incident

Timeline, root cause, what detection worked or missed, action items with owners and dates. Add a monitoring or test change for each root cause.
