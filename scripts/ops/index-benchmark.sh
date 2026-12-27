#!/usr/bin/env bash
# Measures what the foreign-key index migration changes, on the application's own ai_conversations / ai_messages tables, with synthetic volume
# in a scratch database: 20,000 conversations x 25 messages = 500,000 rows. Reports median of 15 runs of EXPLAIN ANALYZE "Execution Time".
# Usage: scripts/ops/index-benchmark.sh [out.json]       (needs a migrated source database "nelsis" without the Phase 18 index migration applied)
set -euo pipefail
cd "$(dirname "$0")/../.."
export PGPASSWORD=nelsis; H=(-h 127.0.0.1 -U nelsis); DB=nelsis_perf; OUT=${1:-docs/security/index-benchmark.json}
psql "${H[@]}" postgres -qc "drop database if exists $DB" -c "create database $DB template nelsis"
psql "${H[@]}" $DB -q <<'SQL'
insert into ai_conversations (id, channel, status, model, audience, created_at, updated_at)
select upper(lpad(to_hex(g),26,'0')), 'portal', 'open', 'm', 'customer', now(), now() from generate_series(1,20000) g;
insert into ai_messages (id, ai_conversation_id, role, content, redactions, created_at, updated_at)
select upper(lpad(to_hex(100000+g),26,'0')), upper(lpad(to_hex(1+(g%20000)),26,'0')), 'user', md5(g::text), 0, now(), now() from generate_series(1,500000) g;
analyze ai_conversations; analyze ai_messages;
SQL
median() { python3 -c "import sys,statistics as s;v=[float(x) for x in sys.stdin.read().split()];print(round(s.median(v),3))"; }
run() { # $1 = sql (executed inside a rolled-back transaction when it writes)
  for i in $(seq 1 15); do
    psql "${H[@]}" $DB -At -c "begin; explain (analyze, timing off) $1; rollback;" | sed -n 's/.*Execution Time: \([0-9.]*\) ms/\1/p'
  done | median
}
Q_READ="select * from ai_messages where ai_conversation_id = '00000000000000000000004E20'"
Q_DEL="delete from ai_conversations where id = '00000000000000000000004E20'"
echo "before index migration"; B_READ=$(run "$Q_READ"); B_DEL=$(run "$Q_DEL"); echo "  read ${B_READ} ms, cascade delete ${B_DEL} ms"
(cd apps/api && DB_DATABASE=$DB DB_HOST=127.0.0.1 DB_USERNAME=nelsis DB_PASSWORD=nelsis php artisan migrate --force --no-interaction >/dev/null)
psql "${H[@]}" $DB -qc "analyze ai_messages"
echo "after index migration"; A_READ=$(run "$Q_READ"); A_DEL=$(run "$Q_DEL"); echo "  read ${A_READ} ms, cascade delete ${A_DEL} ms"
IDX=$(psql "${H[@]}" $DB -Atc "select count(*) from pg_indexes where indexname like 'fk\_%'")
python3 - <<PY
import json
r={"rows":{"ai_conversations":20000,"ai_messages":500000},"runs_per_query":15,"statistic":"median of EXPLAIN ANALYZE execution time (ms)",
 "read_messages_of_one_conversation_ms":{"before":$B_READ,"after":$A_READ},"cascade_delete_one_conversation_ms":{"before":$B_DEL,"after":$A_DEL},"indexes_added":$IDX}
for k in ("read_messages_of_one_conversation_ms","cascade_delete_one_conversation_ms"):
    r[k]["speedup_x"]=round(r[k]["before"]/max(r[k]["after"],0.001),1)
json.dump(r,open("$OUT","w"),indent=2); print(json.dumps(r,indent=2))
PY
psql "${H[@]}" postgres -qc "drop database $DB"
