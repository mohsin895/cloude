#!/usr/bin/env bash
# Builds the website against a temporary e2e API, then runs the Playwright suite (which starts both servers).
# Needs PostgreSQL (database nelsis_e2e, created if missing), Redis and Google Chrome (or PW_CHANNEL=chromium).
set -euo pipefail
cd "$(dirname "$0")"
API_DIR=../apps/api
export PGPASSWORD="${DB_PASSWORD:-nelsis}"
psql -h "${DB_HOST:-127.0.0.1}" -U "${DB_USERNAME:-nelsis}" -d postgres -tc "SELECT 1 FROM pg_database WHERE datname='nelsis_e2e'" | grep -q 1 \
  || createdb -h "${DB_HOST:-127.0.0.1}" -U "${DB_USERNAME:-nelsis}" nelsis_e2e
( cd "$API_DIR" && APP_ENV=local DB_DATABASE=nelsis_e2e php artisan migrate:fresh --seed --force >/dev/null )
( cd "$API_DIR" && APP_ENV=local DB_DATABASE=nelsis_e2e QUEUE_CONNECTION=sync NELSIS_SITE_KEY=e2e-site-key php artisan serve --port=8001 >/tmp/e2e-build-api.log 2>&1 & echo $! > /tmp/e2e-build-api.pid )
stop_api() { pkill -P "$(cat /tmp/e2e-build-api.pid)" 2>/dev/null || true; kill "$(cat /tmp/e2e-build-api.pid)" 2>/dev/null || true; }
trap stop_api EXIT
sleep 2
( cd ../apps/web && rm -rf .next/cache/fetch-cache && NELSIS_API_URL=http://127.0.0.1:8001 NELSIS_API_SITE_KEY=e2e-site-key npx next build >/tmp/e2e-build-web.log 2>&1 )
stop_api
status=0
npx playwright test --config=playwright.config.ts "$@" || status=$?
exit "$status"
