#!/bin/sh
# Run from the repo root on a disposable local/CI Compose stack.
set -eu
src=qa_master_copy_$(date +%s)_$$
dst=${src}_clean_check
script=infrastructure/scripts/prepare-clean-trial.sh
pg() { docker compose exec -T postgres sh -c 'export PGUSER="$POSTGRES_USER"; exec "$@"' sh "$@"; }
query() { pg psql -XqAt -v ON_ERROR_STOP=1 -d "$1" -c "$2"; }
run() { docker compose exec -T -e POSTGRES_DB="$src" postgres sh -s -- "$@" < "$script"; }
reject() { if run "$@"; then echo "Expected rejection: $1" >&2; exit 1; fi; }

pg createdb -T template0 "$src"
docker compose run --rm --no-deps -e DB_DATABASE="$src" api php artisan migrate --force --no-interaction
reject preview
pg psql -Xq -v ON_ERROR_STOP=1 -d "$src" <<'SQL'
INSERT INTO users(email,account_type) VALUES ('fixture@qa.invalid','CUSTOMER'),('operator@qa.invalid','STAFF');
INSERT INTO audit_logs(action,subject_type,subject_id,request_id) SELECT 'TrialOperationsSeeded','user',id,gen_random_uuid() FROM users WHERE email='fixture@qa.invalid';
INSERT INTO products(name,slug,status,published_at) VALUES ('Catalog fixture','fixture','PUBLISHED',now());
INSERT INTO orders(number,user_id,selling_method,payment_due_at) SELECT 'SIMULATED',id,'READY_TO_SHIP',now() FROM users WHERE email='fixture@qa.invalid';
CREATE TABLE unexpected_fixture (v integer);
INSERT INTO unexpected_fixture VALUES (42);
SQL
plan=$(run preview)
stale=$(printf '%s\n' "$plan" | tail -1)
query "$src" "INSERT INTO orders(number,user_id,selling_method,payment_due_at) SELECT 'NOT-SEEDED',id,'READY_TO_SHIP',now() FROM users WHERE email='operator@qa.invalid'"
reject prepare "$dst" "$stale"
plan=$(run preview)
printf '%s\n' "$plan" | grep 'NOT-SEEDED.*periksa manual'
token=$(printf '%s\n' "$plan" | tail -1)
reject prepare "$src" "$token"
run prepare "$dst" "$token"
reject prepare "$dst" "$token"
[ "$(query "$src" "SELECT (SELECT count(*) FROM orders),(SELECT status FROM products WHERE slug='fixture')")" = '2|PUBLISHED' ]
[ "$(query "$dst" "SELECT (SELECT count(*) FROM orders),(SELECT count(*) FROM users),(SELECT count(*) FROM unexpected_fixture),(SELECT status FROM products WHERE slug='fixture')")" = '0|0|0|DRAFT' ]
[ "$(query "$dst" "SELECT count(*) FROM pg_trigger WHERE tgname='audit_append_only' AND tgenabled='O'")" = 1 ]
query "$dst" "INSERT INTO products(name,slug) VALUES ('Next','next')"
printf 'Clean candidate and refusal checks passed.\n'
