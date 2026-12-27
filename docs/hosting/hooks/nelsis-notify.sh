#!/usr/bin/env bash
# Sends a signed hosting event to NELSIS CLOUD.  Usage: nelsis-notify.sh <event-type> <username>
#   event types: account.created account.suspended account.unsuspended account.removed
#                account.package_changed quota.warning backup.completed
# Configure once per server (values from Admin → Hosting panels → server → "Show webhook URL and secret"):
#   /etc/nelsis/webhook.conf   (chmod 600, owned by root)
#     NELSIS_WEBHOOK_URL="https://api.example.com/api/v1/hosting/webhooks/<server id>"
#     NELSIS_WEBHOOK_SECRET="<secret>"
# The receiver only queues a re-read of the account through the panel API; it never trusts the payload.
set -euo pipefail
source /etc/nelsis/webhook.conf
type="$1"; user="$2"
[[ "$user" =~ ^[A-Za-z0-9_.-]{1,64}$ ]] || { echo "bad username" >&2; exit 2; }
body=$(printf '{"type":"%s","username":"%s"}' "$type" "$user")
ts=$(date +%s)
id="$(hostname -s)-$(date +%s%N)-$RANDOM"
sig=$(printf '%s.%s' "$ts" "$body" | openssl dgst -sha256 -hmac "$NELSIS_WEBHOOK_SECRET" -r | cut -d' ' -f1)
curl -fsS --max-time 10 --retry 3 -X POST "$NELSIS_WEBHOOK_URL" \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -H "X-Nelsis-Event-Id: $id" -H "X-Nelsis-Timestamp: $ts" -H "X-Nelsis-Signature: $sig" \
  --data "$body" >/dev/null
