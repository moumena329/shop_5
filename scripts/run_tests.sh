#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose cp laravel-app/tests/. app-1:/var/www/html/tests/
docker compose exec \
  -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
  -e CACHE_STORE=array -e LOG_CHANNEL=null \
  -e RABBITMQ_ENABLED=false -e BROADCAST_CONNECTION=null \
  -e METRICS_DRIVER=memory \
  app-1 php artisan test "$@"

echo ""
echo "--- Running email-worker pytest ---"
docker compose cp email-worker/tests/. email-worker-1:/app/tests/
docker compose exec email-worker-1 python -m pytest -v
