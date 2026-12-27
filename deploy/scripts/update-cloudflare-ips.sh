#!/usr/bin/env bash
# Rewrites docker/nginx/snippets/cloudflare-ips.conf from Cloudflare's published ranges, then rebuilds the nginx image on next deploy.
# Run on a machine that can reach cloudflare.com. Review the diff before deploying.
set -euo pipefail
cd "$(dirname "$0")/.."
out=docker/nginx/snippets/cloudflare-ips.conf
v4=$(curl -fsS https://www.cloudflare.com/ips-v4); v6=$(curl -fsS https://www.cloudflare.com/ips-v6)
[ -n "$v4" ] && [ -n "$v6" ] || { echo "empty answer from cloudflare.com" >&2; exit 1; }
{
  echo "# Cloudflare edge ranges (https://www.cloudflare.com/ips). Retrieved $(date -u +%F) by scripts/update-cloudflare-ips.sh."
  echo "# Only these addresses (and the private ranges below) may tell nginx the visitor's address."
  for c in $v4 $v6; do echo "set_real_ip_from $c;"; done
  printf 'set_real_ip_from 10.0.0.0/8;\nset_real_ip_from 172.16.0.0/12;\nset_real_ip_from 192.168.0.0/16;\nreal_ip_header CF-Connecting-IP;\nreal_ip_recursive off;\n'
} > "$out.new"
mv "$out.new" "$out"; echo "updated $out ($(grep -c '^set_real_ip_from' "$out") ranges)"
