#!/usr/bin/env bash
# cPanel standardized hook → nelsis-notify.sh. cPanel passes the event context as JSON on stdin,
# with the hook name in .context.event and the account in .data.user (or .data.username).
set -euo pipefail
input=$(cat)
event=$(printf '%s' "$input" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("context",{}).get("event",""))')
user=$(printf '%s' "$input" | python3 -c 'import json,sys; d=json.load(sys.stdin).get("data",{}); print(d.get("user") or d.get("username") or "")')
case "$event" in
  Accounts::suspendacct)   type=account.suspended ;;
  Accounts::unsuspendacct) type=account.unsuspended ;;
  Accounts::Remove)        type=account.removed ;;
  Accounts::change_package) type=account.package_changed ;;
  *) echo '{"status":1}'; exit 0 ;;
esac
[ -n "$user" ] && /usr/local/bin/nelsis-notify.sh "$type" "$user" || true
echo '{"status":1}'   # never block the panel action
