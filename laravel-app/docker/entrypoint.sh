#!/usr/bin/env bash
set -euo pipefail
cd /var/www/html

wait_for() {
  for _ in $(seq 1 90); do
    if (echo > "/dev/tcp/$1/$2") >/dev/null 2>&1; then return 0; fi
    sleep 1
  done
  echo "timeout waiting for $1:$2" >&2; exit 1
}

wait_for "${DB_HOST}" "${DB_PORT}"
wait_for "${WAREHOUSE_ADDR%%:*}" "${WAREHOUSE_ADDR##*:}"

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
  DB_READ_HOST="${DB_HOST}" php artisan migrate --force
  DB_READ_HOST="${DB_HOST}" php artisan db:seed --force
fi

php artisan storage:link >/dev/null 2>&1 || true
chown -R www-data:www-data storage bootstrap/cache

exec apache2ctl -D FOREGROUND