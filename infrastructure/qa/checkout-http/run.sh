#!/bin/sh
set -eu
: "${QA_API_IMAGE:?Set QA_API_IMAGE to the release image to benchmark}"
dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
project="snowgo-checkout-$(openssl rand -hex 8)"
QA_DB_PASSWORD=$(openssl rand -hex 32)
QA_APP_KEY="base64:$(openssl rand -base64 32)"
export QA_DB_PASSWORD QA_APP_KEY
dc() { docker compose --env-file /dev/null -f "$dir/compose.yml" -p "$project" "$@"; }
trap 'dc down -v' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
dc up -d --wait --wait-timeout 120
api=$(dc ps -q api)
docker inspect --format 'api_image_id={{.Image}}' "$api"
docker info --format 'docker_cpus={{.NCPU}} docker_memory_bytes={{.MemTotal}}'
dc exec -T api php < "$dir/benchmark.php"
