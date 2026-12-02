#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
RATE="${RATE:-40}"; DURATION="${DURATION:-45s}"
mkdir -p perf-results

wait_app() { for _ in $(seq 1 90); do curl -fs http://localhost:8000/up >/dev/null 2>&1 && return 0; sleep 1; done; echo "app not ready"; exit 1; }

configure() {
  PERF_EAGER_LOADING="$1" PERF_CACHE_ENABLED="$2" DB_READ_HOST="$3" API_RATE_LIMIT=1000000 \
    docker compose up -d --force-recreate app >/dev/null
  wait_app
  docker compose exec -T redis redis-cli FLUSHALL >/dev/null
}

indexes() { docker compose exec -T app php artisan perf:indexes "$1" >/dev/null; }

run() {
  local name="$1"
  echo "=== $name  (rate=$RATE/s, duration=$DURATION)"
  docker compose --profile load run --rm -T -e RATE="$RATE" -e DURATION="$DURATION" k6 \
    run --summary-export="/results/$name.json" /scripts/load.js > "perf-results/$name.txt" 2>&1 || true
  tail -n 25 "perf-results/$name.txt" | grep -E "http_req_duration|http_304|x_cache|http_req_failed" || true
}

n=$(docker compose exec -T app-db psql -U shop -d shop -tAc "SELECT count(*) FROM orders o JOIN users u ON u.id = o.user_id WHERE u.email = 'customer1@example.com'" | tr -d '\r ')
if [ "${n:-0}" -lt 100 ]; then
  echo "customer1 has only ${n:-0} orders. Run first:  docker compose exec app php artisan perf:seed --hot-users-only"
  exit 1
fi
echo "customer1 orders: $n"

indexes drop
docker compose exec -T app php artisan perf:explain > perf-results/explain_before.txt
configure false false app-db;          run 1_baseline
                configure true  false app-db;          run 2_eager_loading
indexes create
docker compose exec -T app php artisan perf:explain > perf-results/explain_after.txt
                                                       run 3_indexes
                configure true  true  app-db;          run 4_cache_etag
                configure true  true  app-db-replica;  run 5_replica

if command -v jq >/dev/null 2>&1; then
  out=perf-results/summary.md
  {
    echo "| Run | Endpoint | p50 (ms) | p95 (ms) | p99 (ms) |"
    echo "|---|---|---|---|---|"
    for f in 1_baseline 2_eager_loading 3_indexes 4_cache_etag 5_replica; do
      for m in "http_req_duration" "http_req_duration{endpoint:products_list}" "http_req_duration{endpoint:product_detail}" "http_req_duration{endpoint:my_orders}"; do
        jq -r --arg run "$f" --arg m "$m" '
          .metrics[$m] | select(. != null) | (.values // .) |
          "| \($run) | \($m | sub("http_req_duration"; "all") | sub("\\{endpoint:"; "") | sub("\\}"; "")) | \((.med*100|round)/100) | \(((.["p(95)"])*100|round)/100) | \(((.["p(99)"])*100|round)/100) |"
        ' "perf-results/$f.json"
      done
    done
  } > "$out"
  cat "$out"
else
  echo "jq not found: read perf-results/*.txt instead"
fi
echo "Restoring optimized state..."
indexes create; configure true true app-db-replica
