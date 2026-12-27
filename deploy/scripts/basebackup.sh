#!/usr/bin/env bash
# Physical base backup for point-in-time recovery. Pairs with the WAL archive (volume wal-archive, archive_timeout=60 s).
# Run weekly (cron) and keep it with the WAL archive off-host. Usage: basebackup.sh
set -euo pipefail
cd "$(dirname "$0")/.."
DIR="${BACKUP_DIR:-/var/backups/nelsis}/base"; PASS="${BACKUP_PASSPHRASE_FILE:-/etc/nelsis/backup.pass}"
STACK="docker compose -f docker-compose.prod.yml --env-file env/stack.env"
mkdir -p "$DIR"; umask 077
OUT="$DIR/base-$(date -u +%Y%m%dT%H%M%SZ).tar.gz.enc"
$STACK exec -T postgres sh -c 'pg_basebackup -U "$POSTGRES_USER" -D - -Ft -z -X none -c fast' \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$PASS" -out "$OUT"
[ -s "$OUT" ] || { echo "empty base backup" >&2; exit 1; }
sha256sum "$OUT" > "$OUT.sha256"
# Copy the WAL archive next to it (new segments only)
docker run --rm -v nelsis_wal-archive:/wal:ro -v "$DIR/wal":/out alpine sh -c 'mkdir -p /out && cp -un /wal/* /out/ 2>/dev/null || true'
echo "base backup ok: $OUT"
