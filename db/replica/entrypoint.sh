#!/bin/sh
set -e
PGDATA=/var/lib/postgresql/data

if [ ! -s "$PGDATA/PG_VERSION" ]; then
  echo "[replica] waiting for primary..."
  until pg_isready -h app-db -p 5432 -U shop -d shop >/dev/null 2>&1; do sleep 1; done
  echo "[replica] taking base backup"
  rm -rf "$PGDATA"/* 2>/dev/null || true
  pg_basebackup -h app-db -p 5432 -U replicator -D "$PGDATA" -Fp -Xs -R
  chmod 700 "$PGDATA"
fi

echo "[replica] starting in hot standby mode"
exec postgres -c hot_standby=on
