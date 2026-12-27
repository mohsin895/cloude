#!/usr/bin/env bash
# Prove a backup restores: restores the newest (or given) backup into a throw-away database and counts rows. Never touches production data.
# Usage: restore-verify.sh [backup-file]
set -euo pipefail
cd "$(dirname "$0")/.."
DIR="${BACKUP_DIR:-/var/backups/nelsis}"; PASS="${BACKUP_PASSPHRASE_FILE:-/etc/nelsis/backup.pass}"
FILE="${1:-$(ls -1t "$DIR"/nelsis-*.dump.enc | head -1)}"
STACK="docker compose -f docker-compose.prod.yml --env-file env/stack.env"
DB="restore_check_$(date -u +%s)"
$STACK exec -T postgres sh -c "createdb -U \"\$POSTGRES_USER\" $DB"
trap '$STACK exec -T postgres sh -c "dropdb -U \"\$POSTGRES_USER\" --if-exists '"$DB"'"' EXIT
START=$(date +%s)
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$PASS" -in "$FILE" | $STACK exec -T postgres sh -c "pg_restore -U \"\$POSTGRES_USER\" -d $DB --no-owner --exit-on-error"
TABLES=$($STACK exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d $DB -Atc \"select count(*) from information_schema.tables where table_schema='public'\"")
USERS=$($STACK exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d $DB -Atc 'select count(*) from users'")
echo "restore ok in $(( $(date +%s) - START )) s: $TABLES tables, $USERS users (file: $FILE)"
