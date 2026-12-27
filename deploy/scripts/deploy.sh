#!/usr/bin/env bash
# Deploy an image tag on the production host. Usage: deploy/scripts/deploy.sh <tag>
# Order: pull -> pre-deploy backup -> migrate (forward-only, backward compatible) -> switch containers -> smoke test -> auto-rollback on failure.
set -euo pipefail
cd "$(dirname "$0")/.."
TAG="${1:?usage: deploy.sh <image-tag>}"
STACK="docker compose -f docker-compose.prod.yml --env-file env/stack.env"
PREV="$(grep -E '^TAG=' env/stack.env | cut -d= -f2 || true)"
WEB_URL="https://$(grep -E '^WEB_HOST=' env/stack.env | cut -d= -f2)"
API_URL="https://$(grep -E '^API_HOST=' env/stack.env | cut -d= -f2)"

echo "deploying $TAG (previous: ${PREV:-none})"
sed -i "s/^TAG=.*/TAG=$TAG/" env/stack.env
[ "${SKIP_PULL:-0}" = 1 ] || $STACK pull api web nginx
$STACK up -d postgres redis
echo "pre-deploy backup"; ./scripts/backup.sh pre-deploy-"$TAG"
$STACK run --rm --no-deps api php artisan nelsis:preflight --no-interaction # refuse to deploy with development leftovers
$STACK run --rm --no-deps api php artisan migrate --force --no-interaction
$STACK run --rm --no-deps api sh -c 'php artisan config:cache && php artisan route:cache && php artisan event:cache && php artisan view:cache'
$STACK up -d --remove-orphans api web nginx scheduler
$STACK exec -T horizon php artisan horizon:terminate || true   # Horizon exits after finishing running jobs; compose restarts it on the new image
$STACK up -d horizon
echo "smoke test"
for i in $(seq 1 30); do
  if curl -fsS --max-time 5 "$API_URL/up" >/dev/null && curl -fsS --max-time 5 "$API_URL/api/v1/health" >/dev/null && curl -fsS --max-time 10 "$WEB_URL/" >/dev/null; then ok=1; break; fi
  sleep 5
done
if [ "${ok:-0}" != 1 ]; then
  echo "SMOKE TEST FAILED: rolling back application containers to ${PREV:?no previous tag}" >&2
  ./scripts/rollback.sh "$PREV" --skip-db
  exit 1
fi
echo "deployed $TAG"
