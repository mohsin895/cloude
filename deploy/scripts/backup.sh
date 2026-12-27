#!/usr/bin/env bash
# Logical, encrypted backup of the production database plus an integrity check. Usage: backup.sh [label]
# Needs on the host: BACKUP_DIR (default /var/backups/nelsis), BACKUP_PASSPHRASE_FILE (default /etc/nelsis/backup.pass, mode 600).
# Continuous WAL archiving (compose: wal-archive volume) provides point-in-time recovery; this dump is the independent second copy.
set -euo pipefail
cd "$(dirname "$0")/.."
LABEL="${1:-scheduled}"
DIR="${BACKUP_DIR:-/var/backups/nelsis}"; PASS="${BACKUP_PASSPHRASE_FILE:-/etc/nelsis/backup.pass}"
mkdir -p "$DIR"; umask 077
OUT="$DIR/nelsis-$(date -u +%Y%m%dT%H%M%SZ)-$LABEL.dump.enc"
STACK="docker compose -f docker-compose.prod.yml --env-file env/stack.env"
$STACK exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --compress=6' \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$PASS" -out "$OUT"
[ -s "$OUT" ] || { echo "empty backup" >&2; exit 1; }
# Verify: decrypt and list the archive table of contents (fails on a corrupt dump).
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$PASS" -in "$OUT" | $STACK exec -T postgres pg_restore --list >/dev/null
sha256sum "$OUT" > "$OUT.sha256"
# Keep 14 days locally. Copy $DIR to off-site, object-locked storage (see docs/operations/database-recovery.md).
find "$DIR" -name 'nelsis-*.enc*' -mtime +14 -delete
echo "backup ok: $OUT ($(du -h "$OUT" | cut -f1))"
