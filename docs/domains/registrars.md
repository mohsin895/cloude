# Phase 11: Domain registration and DNS

## Rules the system enforces

- **Nothing is reported as available, registered, renewed or transferred without the registrar confirming it.** Availability comes from a registrar check at the time of the search and again at the time of adding to the cart. Registration, renewal and transfer are reported as done only after a read-back of the domain at the registrar. A domain whose TLD has no registrar behind it is shown as "unknown", never as available.
- **An unclear outcome is never sent twice.** A timeout or a dropped connection after a registration, renewal or transfer was sent is "ambiguous". The system does not re-send. It reads the domain from the registrar; if that settles it, the order proceeds, and if not the operation goes to `needs_review`. Staff can **Re-check** (read-only) or **Abandon** (with a note). Plain **Retry** is refused for those three actions.
- **A webhook alone changes nothing.** DNSimple does not document signed webhooks, so an incoming event only schedules a re-read of that domain.
- **Paid services start only after payment is verified** (unchanged from earlier phases). A renewal is paid through a `domain_renew` order; the new expiry date is shown only after the registrar confirms it.
- **EPP / auth codes** for transfers in are stored encrypted, never returned by the API (the cart exposes `has_auth_code`), wiped after the registrar accepts them, and redacted from operation logs. Transfer-out codes are emailed by the registrar; we never see or store them.
- **Respecting registry rules:** transfer-out is refused during the 60 days after a registration or registrant change; a renewal may not push the term past 10 years; TLDs that need extended attributes (for example local-presence TLDs) are sent to staff rather than guessed; DNSSEC and transfer lock are offered only for TLDs where staff have confirmed the registry supports them.

## What was built

| Area | Where |
|---|---|
| Registrar adapter contract and DNSimple adapter | `apps/api/app/Modules/Domains/Registrar/` |
| Operation queue, state machine, reconcile | `Services/DomainOperations`, `DomainStateMachine`, `Jobs/RunDomainOperation` |
| Sync (every 15 min), reminders (daily), dispatch (every minute) | `nelsis:domains:sync`, `nelsis:domains:remind`, `nelsis:domains:dispatch` |
| Webhook endpoint | `POST /api/v1/webhooks/domains/{account}/{secret}` (URL shown once; rotate in staff console) |
| Customer API | `/organizations/{org}/domains/*` (portfolio, bulk, nameservers, lock, privacy, DNSSEC, auto-renew, transfer-out, contacts, DNS) |
| Staff API / console | `/staff/domains/*`, `/admin/domains` |
| DNS records | A, AAAA, CNAME, MX, TXT, NS, SRV, CAA, validated per type and published through the registrar's DNS |

Bulk operations (lock, unlock, privacy on/off, auto-renew on/off, name servers) take up to 100 domains and report each skipped domain with the reason.

## DNSimple: what is verified and what is not

Sources: the DNSimple v2 API documentation and official client libraries.

**Verified against the documentation (request shapes asserted in tests with `Http::fake`):** bearer-token auth with an account-scoped path; availability check and prices; contact creation; registration, renewal, transfer-in and transfer cancel; delegation (name servers); auto-renew; WHOIS privacy; DNSSEC; zone records.

**Not verified:**
- **The adapter has never been run against a live DNSimple account from this environment.** Use a sandbox account (`api.sandbox.dnsimple.com`), press *Test connection*, then register a throwaway domain before routing real TLDs.
- The shape of webhook payloads is taken from documentation, not observed.
- Phone number format conversion (DNSimple expects `+CC.NNNN`) is untested against its validator.
- Transfer lock is "Public Preview" at DNSimple; the capability is off per TLD until staff turn it on.
- DNSimple has **no contact-update call**, so a registrant change goes to staff as an `update_contacts` operation in `needs_review`. Staff change it at the registrar, then press *record it*.
- No domain restore. The auth code for transfer-out is emailed by DNSimple.
- TLDs needing extended attributes are not automated.

## Adding another registrar

Implement `RegistrarAdapter`, declare honest `capabilities()`, register it in `RegistrarFactory` and the providers seeder. Capabilities drive what customers see; an operation the adapter does not declare is never offered.

## Running the tests

```
cd apps/api && vendor/bin/pest tests/Feature/Domains   # 26 tests against a stateful in-memory registrar
bash e2e/run.sh                                        # includes e2e/tests/domains.spec.ts with e2e/fake-dnsimple
```
