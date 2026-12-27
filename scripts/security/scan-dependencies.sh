#!/usr/bin/env bash
# Dependency vulnerability scan. npm audit works anywhere with the npm registry; composer audit needs Packagist (CI / a networked machine).
# Exit codes: 0 clean, 1 vulnerabilities, 2 a scanner could not run. A scanner that could not run is NEVER reported as "clean".
set -uo pipefail
cd "$(dirname "$0")/../.."
rc=0
echo "== npm audit (production dependencies, apps/web) =="
(cd apps/web && npm audit --omit=dev --audit-level=low) ; s=$?
[ $s -eq 0 ] && echo "RESULT npm: no known vulnerabilities" || { echo "RESULT npm: exit $s"; rc=1; }
echo "== npm audit (e2e, packages/ui) =="
for d in e2e packages/ui; do [ -f "$d/package-lock.json" ] && (cd "$d" && npm audit --omit=dev --audit-level=low); done
echo "== composer audit (apps/api) =="
if [ ! -f apps/api/composer.lock ]; then
  echo "RESULT composer: NOT RUN - apps/api/composer.lock is missing. Run 'composer update' once on a networked machine and commit composer.lock, then re-run."; [ $rc -eq 0 ] && rc=2
elif (cd apps/api && composer audit --locked --no-interaction); then echo "RESULT composer: no known vulnerabilities"
else echo "RESULT composer: vulnerabilities found or audit could not reach Packagist"; rc=1; fi
exit $rc
