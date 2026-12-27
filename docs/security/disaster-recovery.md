# Disaster recovery: what was tested, what was not

**Plan of record:** `docs/operations/backup.md` (RPO ≤ 15 min, RTO ≤ 4 h, pgBackRest with WAL archiving, replicas, object-storage versioning). That plan describes production infrastructure that does not exist in this repository's environment.
**What Phase 18 added:** a repeatable *logical* backup and restore drill that anyone can run, with measured results. It does not replace the production drill.

## The drill (`scripts/ops/dr-drill.sh`)

1. Build a database from the real migrations, fill it with 500,000 synthetic audit rows and 200 staff MFA secrets encrypted with the application key.
2. `pg_dump` (custom format), restore into a new database with `pg_restore`.
3. Compare: table list and row counts, an order-independent content fingerprint, migration count, unbalanced ledger transactions, negative invoice sequences, unvalidated foreign keys.
4. Decrypt the restored secrets with the right key (must work) and with a wrong key (must fail).

### Result (2026-12-24, `docs/security/dr-drill-result.json`, `passed: true`)

| Measure | Value |
|---|---|
| Tables | 230, 0 mismatches |
| Synthetic rows | 500,000 audit rows, 200 encrypted secrets |
| Source size | 262 MB |
| Dump size / time | 31.9 MB / 2.1 s |
| Restore time | 3.2 s (about 81 MB/s) |
| Content fingerprint | equal |
| Migrations | 50 of 50 present |
| Unbalanced ledger transactions | 0 |
| Negative invoice sequences | 0 |
| Unvalidated foreign keys | 0 |
| Decrypt with the right key | 200 / 200 |
| Decrypt with a wrong key | 0 / 200 |

**What this proves:** the schema and data survive a dump and restore intact, constraints come back validated, and encrypted fields are only readable with the original `APP_KEY` (so the key must be escrowed with the backup).

**What it does not prove:**
* Point-in-time recovery from WAL or pgBackRest. Not tested (no pgBackRest, no archive in this environment).
* RPO/RTO on production-size data. The timings are for a 262 MB database on a shared 2-vCPU sandbox and say nothing about a database that is 1,000 times larger.
* Cross-region copy, object-storage versioning or object lock, Redis loss (queues are rebuildable from the database outbox, not exercised here), DNS cutover, failover to a replica.
* A restore performed by someone who did not write the script, from a cold start, under time pressure.

## Required before go-live

1. Install pgBackRest or WAL-G, run a PITR to a chosen second, record the time.
2. Run the drill monthly on a production snapshot, store the JSON result, alert on failure.
3. Full-site recovery exercise into an empty environment with a stopwatch, using only the runbook.
4. Verify `APP_KEY` escrow by decrypting a backed-up secret on a clean machine.
