#!/usr/bin/env bash
# Secrets scan. Runs detect-secrets over the tracked source tree (never over vendor, node_modules, build output or lock files).
# Usage: scripts/security/scan-secrets.sh        (exit 1 if anything not in the reviewed baseline is found)
set -euo pipefail
cd "$(dirname "$0")/../.."
command -v detect-secrets >/dev/null || { echo "detect-secrets missing: pip install detect-secrets" >&2; exit 2; }
EXCLUDE='(node_modules|/vendor/|\.next/|storage/(logs|framework)|test-results|playwright-report|package-lock\.json|composer\.lock|\.openapi\.json$|\.zip$|secrets-baseline\.json|\.env\.local$)'
files=$(find . -type f \( -name '*.php' -o -name '*.ts' -o -name '*.tsx' -o -name '*.js' -o -name '*.mjs' -o -name '*.json' -o -name '*.md' -o -name '*.yml' -o -name '*.yaml' -o -name '*.env*' -o -name '*.sh' -o -name '*.conf' -o -name '*.toml' \) | grep -Ev "$EXCLUDE" | grep -Ev '/\.env$')
# shellcheck disable=SC2086
detect-secrets scan --all-files $files > /tmp/secrets.raw.json
python3 scripts/security/secrets-report.py /tmp/secrets.raw.json docs/security/secrets-baseline.json
