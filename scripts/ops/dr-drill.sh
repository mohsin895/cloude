#!/usr/bin/env bash
# Backup verification and disaster-recovery drill (logical backup path of docs/operations/backup.md, section 2 "Logical dumps" and 4.3 checks).
# Takes a copy of a source database, adds synthetic volume, dumps it, restores it into a NEW database, and proves the restore is complete:
#   same tables and row counts, same content fingerprint, all migrations present, ledger balanced, encrypted columns decrypt with the right
#   APP_KEY and do NOT decrypt with a wrong one. Timings are written to a JSON file.
# WHAT THIS DOES NOT PROVE: WAL archiving / point-in-time recovery (needs pgBackRest on real infrastructure), cross-region copies, or
# production-size timings. See docs/security/disaster-recovery.md.
# Usage: scripts/ops/dr-drill.sh [source_db=nelsis] [audit_rows=500000] [result_json=docs/security/dr-drill-result.json]
set -euo pipefail
cd "$(dirname "$0")/../.."
SRC=${1:-nelsis}; ROWS=${2:-500000}; OUT=${3:-docs/security/dr-drill-result.json}
export PGPASSWORD=${PGPASSWORD:-nelsis}; H=(-h 127.0.0.1 -U nelsis)
A=nelsis_dr_a; B=nelsis_dr_b; DUMP=/tmp/nelsis_dr.dump
psql "${H[@]}" postgres -qc "drop database if exists $A" -c "drop database if exists $B"
t() { date +%s.%N; }
dur() { python3 -c "print(round($2-$1,2))"; }

s0=$(t); psql "${H[@]}" postgres -qc "create database $A template $SRC"; s1=$(t)
php scripts/ops/dr-crypt.php seed $A >/dev/null
psql "${H[@]}" $A -q <<SQL
insert into audit_logs (id,event,actor_type,auditable_type,auditable_id,new_values,context,ip,request_id,created_at)
select upper(lpad(to_hex(g),26,'0')), 'dr.synthetic.'||(g%20), 'staff', 'order', g::text,
       jsonb_build_object('n',g,'note',md5(g::text)), jsonb_build_object('k',md5((g*7)::text)), ('10.0.'||(g%250)||'.'||(g%200))::inet, md5(g::text),
       now() - (g||' seconds')::interval
from generate_series(1,$ROWS) g;
analyze audit_logs;
SQL
fp() { psql "${H[@]}" "$1" -Atc "select md5(string_agg(id,',' order by id)) from audit_logs"; }
counts() { psql "${H[@]}" "$1" -Atc "select string_agg(table_name||'='||(xpath('/row/c/text()', query_to_xml('select count(*) as c from public.'||quote_ident(table_name), false, true, '')))[1]::text, ',' order by table_name) from information_schema.tables where table_schema='public' and table_type='BASE TABLE'"; }
SRC_COUNTS=$(counts $A); SRC_FP=$(fp $A); SRC_SIZE=$(psql "${H[@]}" $A -Atc "select pg_database_size('$A')")
TABLES=$(psql "${H[@]}" $A -Atc "select count(*) from information_schema.tables where table_schema='public' and table_type='BASE TABLE'")

d0=$(t); pg_dump "${H[@]}" -Fc -Z 6 -f $DUMP $A; d1=$(t); DUMP_SIZE=$(stat -c %s $DUMP)
psql "${H[@]}" postgres -qc "create database $B"
r0=$(t); pg_restore "${H[@]}" -d $B -j 2 --no-owner $DUMP; r1=$(t)
v0=$(t)
DST_COUNTS=$(counts $B); DST_FP=$(fp $B)
MIG_A=$(psql "${H[@]}" $A -Atc "select count(*) from migrations"); MIG_B=$(psql "${H[@]}" $B -Atc "select count(*) from migrations")
LEDGER=$(psql "${H[@]}" $B -Atc "select count(*) from (select ledger_transaction_id from ledger_entries group by 1,currency having sum(debit)<>sum(credit)) x")
SEQ_NEG=$(psql "${H[@]}" $B -Atc "select count(*) from invoice_sequences where last_number<0")
FK_BAD=$(psql "${H[@]}" $B -Atc "select count(*) from pg_constraint where contype='f' and not convalidated")
GOOD=$(php scripts/ops/dr-crypt.php verify $B)
WRONG=$(php scripts/ops/dr-crypt.php verify $B "base64:$(head -c 32 /dev/urandom | base64)")
v1=$(t)

python3 - <<PY
import json
sc,dc="$SRC_COUNTS".split(','),"$DST_COUNTS".split(',')
diff=[x for x in sc if x not in dc]
good,wrong=json.loads('$GOOD'),json.loads('$WRONG')
res={
 "source_database":"$SRC","tables":$TABLES,"synthetic_audit_rows":$ROWS,"source_size_bytes":$SRC_SIZE,"dump_size_bytes":$DUMP_SIZE,
 "seconds":{"clone_source":$(dur $s0 $s1),"dump":$(dur $d0 $d1),"restore":$(dur $r0 $r1),"verify":$(dur $v0 $v1)},
 "table_count_mismatches":diff,"content_fingerprint_equal":"$SRC_FP"=="$DST_FP",
 "migrations":{"source":$MIG_A,"restored":$MIG_B},"unbalanced_ledger_transactions":$LEDGER,"negative_invoice_sequences":$SEQ_NEG,"unvalidated_foreign_keys":$FK_BAD,
 "encrypted_columns":{"right_key":good,"wrong_key":wrong},
 "not_covered":["WAL archiving and point-in-time recovery","pgBackRest repository encryption and retention","cross-region copy","production-size timings","object storage versioning"],
}
res["passed"]= (not diff and res["content_fingerprint_equal"] and $MIG_A==$MIG_B and $LEDGER==0 and $SEQ_NEG==0 and $FK_BAD==0
                and good["failed"]==0 and good["decrypted"]==200 and wrong["decrypted"]==0 and wrong["failed"]==200)
res["restore_throughput_mb_per_s"]=round($SRC_SIZE/1048576/max(res["seconds"]["restore"],0.01),1)
json.dump(res,open("$OUT","w"),indent=2); print(json.dumps(res,indent=2))
PY
psql "${H[@]}" postgres -qc "drop database $A" -c "drop database $B"; rm -f $DUMP
