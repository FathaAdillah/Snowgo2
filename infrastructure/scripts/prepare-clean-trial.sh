#!/bin/sh
# Run inside the PostgreSQL container. Only a newly created candidate is writable.
set -eu
umask 077
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
export PGUSER="${POSTGRES_USER:?}" PGHOST=/var/run/postgresql
src=${POSTGRES_DB:?}
case "$src" in ''|*[!a-z0-9_]*) fail "Unexpected source database name";; esac
export PGOPTIONS='-c default_transaction_read_only=on'
sql() { psql -Xq -v ON_ERROR_STOP=1 -d "$1" -c "$2"; }
value() { psql -XqAt -v ON_ERROR_STOP=1 -d "$1" -c "$2"; }

keep='migrations permissions roles role_has_permissions settings regions units tax_classes reason_codes warehouses bank_accounts couriers courier_services shipping_rates courier_region_codes courier_provider_masters provider_service_codes brands categories collections tags attributes attribute_values products product_variants variant_attribute_values product_categories product_collections product_tags'
orders="SELECT o.id,o.number,o.created_at,o.selling_method,o.total_amount,o.status,o.payment_status,
 CASE WHEN o.user_id=a.subject_id THEN 'akun seeder' ELSE 'periksa manual' END AS sumber
 FROM orders o CROSS JOIN (SELECT subject_id FROM audit_logs WHERE action='TrialOperationsSeeded') a ORDER BY o.id"
review() { value "$src" "SELECT encode(sha256(convert_to(current_database() || ':' || coalesce(string_agg(to_jsonb(r)::text,E'\n' ORDER BY id),''),'UTF8')),'hex') FROM ($orders) r"; }
counts() {
    for table in $keep; do printf "SELECT '%s',count(*) FROM public.%s;\n" "$table" "$table"; done |
        psql -XqAt -v ON_ERROR_STOP=1 -d "$1"
}

mode=${1:-preview}
case "$mode:$#" in preview:0|preview:1|prepare:3) ;; *) fail "Usage: preview | prepare <${src}_clean_DATE> <review-token>";; esac
[ "$(value "$src" "SELECT count(*) FROM audit_logs WHERE action='TrialOperationsSeeded'")" = 1 ] || fail "Missing or ambiguous trial marker"
token=$(review)
if [ "$mode" = preview ]; then
    printf 'Database sumber: %s (read-only). Tidak satu pun pesanan berikut disalin.\n' "$src"
    sql "$src" "$orders"
    printf '\nMaster dan metadata yang disalin (tabel|jumlah):\n'
    counts "$src"
    printf '\nTabel lain TIDAK disalin, termasuk akun, gambar, promo, stok, dan semua transaksi.\n'
    printf 'Jumlah baris yang ditinggalkan (hanya tabel terisi):\n'
    psql -XqAt -v ON_ERROR_STOP=1 -v keep="$keep" -d "$src" <<'SQL'
SELECT format('SELECT %L,count(*) FROM %I.%I HAVING count(*)>0', tablename, schemaname, tablename)
FROM pg_tables WHERE schemaname='public' AND tablename <> ALL(string_to_array(:'keep',' ')) ORDER BY tablename
\gexec
SQL
    printf 'Jika ada data riil yang harus dibawa, berhenti. Tinjau semua order sebelum memakai token:\n%s\n' "$token"
    exit 0
fi

dst=$2
case "$dst" in "${src}_clean_"?*) ;; *) fail "Target must start with ${src}_clean_ and have a suffix";; esac
case "$dst" in *[!a-z0-9_]*) fail "Invalid target name";; esac
[ "${#dst}" -le 63 ] || fail "Database name too long"
[ "$3" = "$token" ] || fail "Order review does not match this snapshot; preview again"
[ "$(value postgres "SELECT count(*) FROM pg_database WHERE datname='$dst'")" = 0 ] || fail "Target already exists; never overwrite it"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
trap 'exit 1' HUP INT TERM
counts "$src" > "$tmp/counts"
# Freeze demo writes, workers and schema changes before prepare (see runbook).
pg_dump --schema-only -Fc --no-owner --no-acl -d "$src" -f "$tmp/schema"
set --
for table in $keep; do set -- "$@" -t "public.$table"; done
pg_dump --strict-names --data-only -Fc --no-owner --no-acl "$@" -d "$src" -f "$tmp/masters"
pg_restore --section=pre-data --no-owner --no-acl -f "$tmp/pre.sql" "$tmp/schema"
pg_restore --data-only --no-owner --no-acl -f "$tmp/data.sql" "$tmp/masters"
pg_restore --section=post-data --no-owner --no-acl -f "$tmp/post.sql" "$tmp/schema"
[ "$(review)" = "$token" ] || fail "Orders changed during export"

# createdb is the only cluster-level write; it fails if a concurrent run took this name.
PGOPTIONS='' createdb -T template0 "$dst"
PGOPTIONS='' psql -Xq -v ON_ERROR_STOP=1 -1 -d "$dst" -o /dev/null -f "$tmp/pre.sql" -f "$tmp/data.sql" -f "$tmp/post.sql" -f - <<'SQL'
SET LOCAL search_path = pg_catalog, public;
UPDATE products SET status='DRAFT', published_at=NULL WHERE status='PUBLISHED';
UPDATE bank_accounts SET active=false WHERE code='TRIAL-BCA';
UPDATE couriers SET active=false WHERE code='TRIAL';
UPDATE courier_services SET active=false WHERE courier_id IN (SELECT id FROM couriers WHERE code='TRIAL');
UPDATE shipping_rates SET active=false WHERE service_id IN (
  SELECT s.id FROM courier_services s JOIN couriers c ON c.id=s.courier_id WHERE c.code='TRIAL'
);
UPDATE warehouses SET active=false,is_default=false WHERE code='TRIAL-WH';
SQL
counts "$dst" > "$tmp/restored"
cmp "$tmp/counts" "$tmp/restored" || fail "Master counts differ; do not use candidate"
[ "$(value "$dst" 'SELECT (SELECT count(*) FROM orders)+(SELECT count(*) FROM users)+(SELECT count(*) FROM invoices)+(SELECT count(*) FROM payments)+(SELECT count(*) FROM inventory_movements)+(SELECT count(*) FROM stored_files)+(SELECT count(*) FROM outbox_events)')" = 0 ] || fail "Unexpected operational data"
printf 'Kandidat %s siap diperiksa. Aplikasi dan database %s tidak dialihkan atau dihapus.\n' "$dst" "$src"
