# Database recovery guide

Targets from the SRS: **RPO ≤ 15 minutes, RTO ≤ 4 hours.** Read `docs/operations/backup.md` for the full plan (pgBackRest/WAL-G on a managed or larger setup); this guide covers the single-host compose stack shipped in `deploy/`.

## What exists, and how much of it has been proven

| Layer | What it gives | Proven? |
|---|---|---|
| Encrypted logical dump every 6 h (`deploy/scripts/backup.sh`) | restore to the moment of the dump, individual-table recovery | Dump/restore mechanism **drilled on the build database** (Phase 18: 230 tables, 500,000 rows, restore 3.2 s). `backup.sh` itself needs its first run on the host. |
| Weekly restore verification (`restore-verify.sh`, cron Sunday 04:00 UTC) | proves the newest dump restores into a scratch database | Script syntax checked; not run on a host |
| WAL archive (`archive_timeout=60`) + weekly base backup (`basebackup.sh`) | point-in-time recovery to any second after the base backup, RPO about 1 minute | **Not drilled.** PITR was never exercised in the build environment. Treat the RPO claim as a design target until you have done the drill below once. |
| Streaming replica | fast failover | not configured in the single-host stack |

**A backup you have not restored is a hope, not a backup.** Do the drill in §5 on staging before launch and every quarter.

## 1. Decide what happened

| Symptom | Likely need |
|---|---|
| Container died, data volume intact | restart: `docker compose up -d postgres` (PostgreSQL replays its own WAL) |
| Host lost, volume lost | restore latest base backup + WAL on a new host (§3) |
| Bad deploy changed or deleted data | PITR to just before the deploy (§3); the deploy script's pre-deploy dump (`pre-deploy-<tag>`) is the fallback |
| One table damaged | restore the dump into a scratch DB and copy the table back (§2) |
| Ransomware/compromise | do **not** restore onto the same host; follow the incident guide, rebuild, then restore (§3) |

## 2. Restore a logical dump (whole database or one table)

```bash
cd /opt/nelsis/deploy
export BACKUP_PASSPHRASE_FILE=/etc/nelsis/backup.pass
F=/var/backups/nelsis/nelsis-<timestamp>-scheduled.dump.enc
sha256sum -c $F.sha256
# scratch restore (safe, production untouched)
./scripts/restore-verify.sh $F
# real restore: stop writers first
docker compose -f docker-compose.prod.yml --env-file env/stack.env stop web api horizon scheduler
docker compose … exec -T postgres sh -c 'dropdb -U $POSTGRES_USER nelsis && createdb -U $POSTGRES_USER nelsis'
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:$BACKUP_PASSPHRASE_FILE -in $F \
  | docker compose … exec -T postgres sh -c 'pg_restore -U $POSTGRES_USER -d nelsis --no-owner --exit-on-error'
docker compose … up -d
```

One table: restore into `restore_check_x` as `restore-verify.sh` does, then `\copy` the table out and in, in a transaction, after review by a second person.

## 3. Point-in-time recovery

1. Stop the stack. Keep the damaged volume (rename it) until recovery is verified.
2. Pick the target time (UTC) just before the damage. Choose the newest base backup older than it.
3. Create an empty data directory, unpack the base backup into it (`openssl enc -d … | tar -xz -C <dir>`), place the WAL segments in `<dir>/../wal`, create `recovery.signal` and add to `postgresql.auto.conf`:
   ```
   restore_command = 'cp /wal/%f %p'
   recovery_target_time = '2027-03-01 09:41:00+00'
   recovery_target_action = 'promote'
   ```
4. Start PostgreSQL on that directory, watch the log for `recovery stopping before commit` then `database system is ready`.
5. Verify (§4) before pointing the application at it.

## 4. Verify after any restore

* `select count(*) from information_schema.tables where table_schema='public'` equals the expected table count (231 at the Phase 19 build, including the migrations table; read `migrate:status` for the current migrations).
* `php artisan migrate:status` shows nothing pending.
* Money: `select currency, sum(debit) - sum(credit) from ledger_entries group by currency` is zero per currency (the ledger is double-entry; the Pest suite asserts the same invariant). Compare the latest invoice number per entity with the numbers staff saw before.
* **`APP_KEY` must be the production key.** Without it MFA secrets and provider credentials cannot be decrypted.
* Redis is not restored. After a restore flush sessions/cache (`redis-cli FLUSHALL` is acceptable, queues are rebuilt from the outbox by `outbox:relay`) and run `php artisan nelsis:payments:reconcile` so payments that completed at gateways during the gap are found.
* Tell finance which window of transactions may be missing (between recovery point and failure) and reconcile gateways and registrars against that window.

## 5. Quarterly drill (record the result in the incident log)

1. On staging, restore the newest dump with `restore-verify.sh` and write down the time.
2. Do a PITR to a time 30 minutes ago and compare row counts of `orders` and `payments` with the live database.
3. Record achieved RPO and RTO. If RTO > 4 h or RPO > 15 min, treat it as an incident.
