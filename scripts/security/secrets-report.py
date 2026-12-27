#!/usr/bin/env python3
"""Compares a detect-secrets result with the reviewed baseline. Prints findings that are not in the baseline; exit 1 if any."""
import json, sys
raw, baseline = sys.argv[1], sys.argv[2]
found = json.load(open(raw))["results"]
try:
    known = {(f, e["hashed_secret"]) for f, es in json.load(open(baseline))["results"].items() for e in es}
except FileNotFoundError:
    known = set()
new = [(f, e["line_number"], e["type"], e["hashed_secret"]) for f, es in found.items() for e in es if (f, e["hashed_secret"]) not in known]
total = sum(len(v) for v in found.values())
print(f"detect-secrets: {total} candidate(s) in {len(found)} file(s); {total - len(new)} reviewed in baseline; {len(new)} NEW")
for f, ln, t, _ in sorted(new):
    print(f"  NEW  {f}:{ln}  {t}")
sys.exit(1 if new else 0)
