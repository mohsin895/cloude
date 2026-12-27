#!/usr/bin/env bash
# Roll the application back to an earlier image tag. Usage: rollback.sh <tag> [--skip-db]
# Application rollback never reverses migrations. Migrations must be backward compatible (expand, then contract in a later release).
# Restoring the database is a separate, deliberate decision: see docs/operations/database-recovery.md.
set -euo pipefail
cd "$(dirname "$0")/.."
TAG="${1:?usage: rollback.sh <tag> [--skip-db]}"
STACK="docker compose -f docker-compose.prod.yml --env-file env/stack.env"
sed -i "s/^TAG=.*/TAG=$TAG/" env/stack.env
$STACK pull api web nginx
$STACK up -d --remove-orphans api web nginx scheduler horizon
$STACK exec -T horizon php artisan horizon:terminate || true
echo "application rolled back to $TAG; database untouched"
