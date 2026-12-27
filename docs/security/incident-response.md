# Incident response runbook

**Status:** written for the NELSIS CLOUD team in Phase 18. It has **not been rehearsed** in a live exercise. Run the tabletop exercises in section 9 before relying on it. Names, phone numbers and on-call tooling are placeholders to fill in; none are invented here.

## 1. Roles

| Role | Does | Filled by |
|---|---|---|
| Incident commander (IC) | Owns the incident, decides, keeps the timeline | on-call engineer, then a named lead |
| Communications lead | Customer notices, status page, regulators | support lead |
| Technical lead | Containment and recovery | engineer with the most context |
| Scribe | Writes the timeline as it happens | anyone not doing the above |
| Legal / data-protection contact | Decides on notification duties | to be named |

## 2. Severity

| Level | Examples | Response start | Updates |
|---|---|---|---|
| SEV1 | Confirmed data exposure, payment manipulation, full outage, credential leak of provider or payment keys | immediately, page IC | every 30 min |
| SEV2 | Partial outage, suspected compromise of one account or admin, failing backups | within 30 min | every 60 min |
| SEV3 | Single-customer issue, vulnerability report without exploitation | same business day | daily |

## 3. First 30 minutes

1. Declare the incident, name the IC, open a private channel and a timeline document. Write down times with timezone (Asia/Dhaka and UTC).
2. **Preserve evidence before changing things:** snapshot the affected host or database, export the relevant audit and integration logs (`audit_logs`, `integration_logs`, `api_logs`), keep web server and WAF logs.
3. Contain (section 4). Prefer reversible actions.
4. Decide severity and who must be told (section 7).

## 4. Containment playbooks

**Leaked or suspected provider/payment credential**
1. In the Integration Center, disable the connection (stops outbound use immediately). Then rotate the credential at the provider. Re-enter it (stored encrypted), run the connection test, re-enable.
2. Search `integration_logs` for calls made during the exposure window. Credentials are never logged, so absence of the key in logs is expected; look at call patterns and sources.
3. For gateway keys: review payments in the window for unexpected refunds or captures; refunds require approval by design, check the approval queue.

**Compromised staff account**
1. Revoke all tokens for the staff user and disable the account (staff management). MFA reset requires a second administrator.
2. Review that user's `audit_logs` for the exposure window: permission changes, exports, refunds, settings, API key creation. Revert changes through the normal screens so the revert is audited.
3. Rotate anything the account could read or create (API keys, webhook secrets).

**Compromised customer account**
1. Lock the account, revoke sessions and API keys, require password reset (these actions exist in staff tools and are audited).
2. Check orders, payment methods added, DNS/mailbox changes and support requests since the first suspicious login (login history shows new devices).

**Suspected `APP_KEY` exposure**
1. This is SEV1: every encrypted field (MFA secrets, provider credentials) is exposed to whoever has both the key and a database copy.
2. Generate a new key, re-encrypt all encrypted columns with a maintenance script (not yet written; build and rehearse it before it is needed), force MFA re-enrolment, rotate every provider credential.

**Web attack or traffic flood**
1. Check the edge dashboard. Turn on stricter modes (see `waf-ddos.md`): challenge mode, country or ASN blocks, lower per-IP limits.
2. Origin must only accept the edge's addresses. If origin is reachable directly, lock it down first.
3. Scale workers only if the load is legitimate.

**Data exposure through a bug**
1. Feature-flag or disable the endpoint at the edge (block the path). 2. Identify which records were reachable and who requested them from API logs. 3. Fix, add a regression test, deploy.

**Bad deploy / data corruption** → `disaster-recovery.md` (rollback and point-in-time recovery).

## 5. Eradication and recovery

Remove the cause (patch, key rotation, account removal), verify with the same test that proved the issue, restore service in stages, watch error rate, queue depth and login failures for 24 hours. Do not announce "resolved" until monitoring shows it.

## 6. Evidence handling

Keep copies read-only with hash values. Record who accessed them. Do not delete logs during an incident. Retention for incident evidence: at least 12 months, or longer if legal advice says so.

## 7. Notification

* **Customers:** status page for service impact (Status module); direct email for affected accounts. State what happened, what data, what we did, what they should do. No speculation, no promise that "no data was accessed" unless logs prove it.
* **Regulators and card networks:** depends on jurisdiction and data involved. The legal contact decides. Bangladesh and the customers' own jurisdictions (for example GDPR, 72 hours from awareness) may apply. This document does not give legal advice.
* **Payment providers and registrars:** notify when their credentials or their customers' data are involved, as their contracts require.

## 8. After the incident

Blameless review within five working days: timeline, root cause, what detection missed, what slowed us, actions with owners and dates. Add or update tests and alerts. Update this runbook.

## 9. Tabletop exercises to run (not yet done)

1. Provider API key found in a public repository.
2. Staff laptop stolen with an active session.
3. Customer reports seeing another customer's invoice.
4. Primary database host lost; restore from backup.
5. Flood against `/api/v1/public/*` while checkout must stay up.

## 10. Contacts (fill in)

On-call rotation: ______ · Hosting provider: ______ · Edge provider: ______ · Payment gateways: ______ · Registrar: ______ · Legal: ______
