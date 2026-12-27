#!/usr/bin/env bash
# Regenerates docs/integration/erd.md from a freshly migrated database. Usage: DB=nelsis_migrate bash scripts/docs/generate-erd.sh
set -euo pipefail
DB="${DB:-nelsis_migrate}"; export PGPASSWORD="${PGPASSWORD:-nelsis}"
q() { psql -h "${DB_HOST:-127.0.0.1}" -U "${DB_USER:-nelsis}" "$DB" -Atc "$1"; }
out="$(dirname "$0")/../../docs/integration/erd.md"
{
echo "# Final database ERD"
echo
echo "Generated from the migrated PostgreSQL schema by \`scripts/docs/generate-erd.sh\` on $(date -u +%F). Do not edit by hand."
echo
echo "- Tables: $(q "select count(*) from information_schema.tables where table_schema='public' and table_type='BASE TABLE'")"
echo "- Foreign keys: $(q "select count(*) from pg_constraint where contype='f'")"
echo "- Unique constraints/indexes: $(q "select count(*) from pg_indexes where schemaname='public' and indexdef like '%UNIQUE%'")"
echo "- Check constraints: $(q "select count(*) from pg_constraint where contype='c' and connamespace='public'::regnamespace")"
echo
echo "## Core commerce and money flow"
echo
echo '```mermaid'
echo 'erDiagram'
core="organizations users services plans orders order_items order_item_services payments payment_allocations invoices invoice_lines refunds subscriptions ledger_transactions ledger_entries provisioning_jobs wallets domains hosting_accounts servers"
inlist=$(printf "'%s'," $core | sed 's/,$//')
q "select distinct c.relname||' ||--o{ '||p.relname||' : \"'||a.attname||'\"' from pg_constraint k join pg_class c on c.oid=k.conrelid join pg_class p on p.oid=k.confrelid join pg_attribute a on a.attrelid=k.conrelid and a.attnum=k.conkey[1] where k.contype='f' and c.relname in ($inlist) and p.relname in ($inlist) and c.relname<>p.relname order by 1" | sed 's/^\([a-z_]*\) ||--o{ \([a-z_]*\)/\2 ||--o{ \1/' | sed 's/^/    /'
echo '```'
echo
echo "## Every table, its foreign keys and why they exist"
echo
echo "| Table | Rows reference | Referenced by |"
echo "|---|---|---|"
q "select c.relname, coalesce((select string_agg(distinct p.relname,', ' order by p.relname) from pg_constraint k join pg_class p on p.oid=k.confrelid where k.conrelid=c.oid and k.contype='f'),'—'), coalesce((select string_agg(distinct r.relname,', ' order by r.relname) from pg_constraint k join pg_class r on r.oid=k.conrelid where k.confrelid=c.oid and k.contype='f' and r.oid<>c.oid),'—') from pg_class c where c.relkind='r' and c.relnamespace='public'::regnamespace order by 1" | awk -F'|' '{printf "| `%s` | %s | %s |\n",$1,$2,$3}'
echo
echo "## Protection against deletion and change"
echo
echo "| Table | Guard |"
echo "|---|---|"
q "select event_object_table, string_agg(distinct trigger_name,', ') from information_schema.triggers where trigger_schema='public' group by 1 order by 1" | awk -F'|' '{printf "| `%s` | %s |\n",$1,$2}'
} > "$out"
echo "wrote $out"
