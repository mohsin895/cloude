# Remaining limitations (what is not done and why)

Nothing below is hidden by the software: provider-dependent features show as unavailable or manual until configured.

## Cannot be done without something only the owner has

1. **No live provider has been called.** Payment gateways, registrar, control panels, hypervisors, Mailcow, Postmark, AI, Google/Meta. Needs sandbox credentials, then production credentials, per provider.
2. **No container was built or run.** The sandbox has no container engine. `deploy/` is validated for syntax and compose configuration only. First build, first migration against a real volume, TLS issue and rollback must be rehearsed on a staging host.
3. **No `composer.lock`; PHP dependencies were not audited.** The package registry is not reachable from the sandbox. Run `composer update`, commit the lock, run `composer audit`, then the security workflow does it on every change. (npm audit: 0 findings.)
4. **No penetration test; the WAF/DDoS edge was not applied.** The application supports the origin lock and edge header; the rules in `docs/security/waf-ddos.md` have not run in front of a real edge.
5. **No production-scale load test.** Measured on a 2-core sandbox with PHP's built-in server only.
6. **Backup restore was drilled on a sandbox copy only** (230 tables, 500,000 rows, restore 92.8 MB/s). Point-in-time recovery from archived WAL was never exercised.
7. **Incident response not rehearsed with people.**
8. **Live payment go-live check** (a small real payment, refund, reconciliation against the gateway statement) not done.

## Design limitations

9. **Four stores of provider credentials** (payment gateways, hosting servers, compute provider accounts, integration connections). All encrypted, none returned by an API. The integration center shows health of all of them but is not yet the single store. Merging means re-keying stored secrets and touching every adapter; do it with live accounts available to test against.
10. **Twelve backend routes without a screen** (AI anomaly/forecast/classify, customer chat list, security-event lists, SSO discovery, quote preview). They are authorised and tested at the API level.
11. **Parallel operation and usage tables per provider family** are intentional (different states per family).
12. **Sandbox performance figures** are relative evidence, not capacity.
13. **Accessibility**: automated checks pass except carry-over findings (colour contrast on a few muted labels, label/accessible-name mismatches, three SEO length warnings). No manual screen-reader pass.
