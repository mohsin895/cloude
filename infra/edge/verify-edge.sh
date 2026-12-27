#!/usr/bin/env bash
# Black-box check of what a visitor sees. Run it against the PUBLIC hostname after the edge is configured, and against the ORIGIN address
# directly (should be refused). It reports facts; it does not prove the absence of weaknesses.
# Usage: verify-edge.sh https://www.example.com [https://origin-ip-or-host]
set -u
site="${1:?site url}"; origin="${2:-}"; fail=0
chk() { if eval "$2"; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h=$(curl -sIk --max-time 15 "$site/"); 
chk "HTTPS responds" '[ -n "$h" ]'
for hd in strict-transport-security x-content-type-options x-frame-options content-security-policy referrer-policy permissions-policy cross-origin-opener-policy; do
  chk "header $hd" 'echo "$h" | grep -qi "^$hd:"'
done
chk "no X-Powered-By" '! echo "$h" | grep -qi "^x-powered-by:"'
chk "no server version" '! echo "$h" | grep -Ei "^server:" | grep -Eq "[0-9]+\.[0-9]+"'
chk "/.env is not served" '[ "$(curl -sk -o /dev/null -w %{http_code} --max-time 15 "$site/.env")" != "200" ]'
chk "/storage/ is not served" '[ "$(curl -sk -o /dev/null -w %{http_code} --max-time 15 "$site/storage/")" != "200" ]'
chk "http redirects to https" '[ "$(curl -s -o /dev/null -w %{http_code} --max-time 15 "http://${site#https://}/")" =~ ^30[1278]$ ]'
if [ -n "$origin" ]; then
  chk "origin refuses requests that bypass the edge" '[ "$(curl -sk -o /dev/null -w %{http_code} --max-time 15 "$origin/api/v1/public/site")" = "403" ]'
fi
exit $fail
