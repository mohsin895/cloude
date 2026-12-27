# Backup and restore plan

**Targets (from the Phase 00 SRS):** RPO ≤ 15 minutes, RTO ≤ 4 hours for the primary database.
**Status:** plan approved for implementation in the infrastructure phase. The tooling below is a recommendation and has not been provisioned yet.

## 1. What is protected

| Data | Store | Method | Retention |
|---|---|---|---|
| All business data | PostgreSQL 16 primary | Continuous WAL archiving, nightly full plus incrementals (pgBackRest or WAL-G), point-in-time recovery | 35 days PITR. Monthly fulls kept 13 months. Yearly fulls kept 7 years (financial records) |
| Uploaded files (KYC, ticket attachments, invoices PDF) | S3-compatible `private_s3` bucket | Bucket versioning, object lock (compliance mode) on the invoice prefix, cross-region replication | Versions 90 days. Invoices 7 years |
| Redis | Queues, cache, locks | Not backed up (derived or transient). Jobs are reproducible from the database outbox and the `jobs`/`failed_jobs` fallback | — |
| Secrets (`APP_KEY`, gateway and provider credentials) | Secrets manager | Manager's own versioning. `APP_KEY` escrowed offline in two sealed copies | Indefinite |

> `APP_KEY` encrypts MFA secrets, provider credentials and payout details (Eloquent `encrypted` casts). A database restore without the matching `APP_KEY` makes those fields unreadable. Back up and rotate it as a database dependency.

## 2. PostgreSQL configuration

```ini
wal_level = replica
archive_mode = on
archive_command = 'pgbackrest --stanza=nelsis archive-push %p'
archive_timeout = 60          # forces a WAL segment at least every minute → RPO well inside 15 min
max_wal_senders = 10
```

* **Repository:** encrypted (`repo1-cipher-type=aes-256-cbc`), stored in a different account and region from production, with deletion protected by object lock.
* **Schedule:** full on Sunday 02:00 Asia/Dhaka, differential daily, incremental every 6 hours, WAL continuous.
* **Streaming replica:** a hot standby in a second availability zone. It is used for failover and as `DB_READ_HOST` for reports. **A replica is not a backup**: it replicates mistakes immediately.
* **Logical dumps:** a weekly `pg_dump --format=custom` of the whole database, kept 8 weeks. It covers extraction of individual tables and recovery independent of the physical format.

## 3. Monitoring

* Alert if the last archived WAL is older than 5 minutes, if a scheduled backup fails, or if the repository has not grown in 24 hours.
* `pgbackrest check` and `pgbackrest info` exported as metrics. The weekly restore drill (§5) is the only proof that backups work.

## 4. Restore procedures

### 4.1 Point-in-time recovery (bad deploy, accidental deletion, data corruption)

```bash
# 1. Freeze writes: put the API in maintenance mode and stop queue workers and the scheduler
php artisan down --retry=60 && php artisan horizon:terminate
# 2. Restore to a NEW cluster (never over the only copy), target just before the incident (UTC)
pgbackrest --stanza=nelsis --type=time --target="2026-12-19 08:41:00+00" \
           --target-action=promote --pg1-path=/var/lib/postgresql/16/restore restore
# 3. Start it, verify (see §4.3), then repoint DB_HOST and restart the app
# 4. Reconcile the gap: replay payment-gateway webhooks received after the target time
#    (gateway_webhook_events keeps event IDs; gateways can resend), run reconciliation for the affected days.
php artisan up
```

### 4.2 Loss of the primary (zone or host failure)

Promote the standby (`pg_ctl promote` or the managed-service failover), repoint `DB_HOST`, then rebuild a new standby from the repository. Expected time is under 30 minutes. RPO is the replication lag, normally seconds.

### 4.3 Verification after any restore

* `php artisan migrate:status`: every migration is `Ran` and none are pending.
* Ledger integrity: `SELECT ledger_transaction_id FROM ledger_entries GROUP BY 1, currency HAVING sum(debit) <> sum(credit);` returns no rows.
* Invoice numbering: there are no gaps per entity and year within `invoice_sequences.last_number`.
* Spot-check that recent orders, payments and tickets match gateway and provider records.
* Decrypt one MFA secret and one provider credential to confirm that the `APP_KEY` matches.

## 5. Drills

| Drill | Frequency | Pass criteria |
|---|---|---|
| Automated restore of the latest backup to a scratch cluster, followed by §4.3 checks | Weekly (CI job) | Succeeds within 2 h, all checks green |
| PITR to a random time in the last 7 days | Monthly | Data matches the audit log up to the target |
| Full DR: region loss, rebuild from repository and IaC | Twice a year | Service restored within the 4 h RTO, data loss within the 15 min RPO |

Each drill is recorded in the operations log with timings. Any miss opens an incident.

## 6. Data protection

* Backups contain personal data and are covered by the privacy policy's retention terms. Encryption is at rest and in transit. Access is limited to two named operators with MFA and is audited.
* Erasure requests are applied to the live database. Restores replay the erasure log (`data_export_requests` and the audit trail) before the restored copy goes back into service.
