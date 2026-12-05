#!/usr/bin/env bash
# Restore a database dump (and optionally a storage archive) made by backup.sh.
#   infrastructure/scripts/restore.sh /var/backups/wme/db-20261204T023000Z.sql.gz [/var/backups/wme/storage-...tar.gz]
# Sending stops during the restore: workers are stopped first and started again afterwards.
set -euo pipefail
cd "$(dirname "$0")/../.."
set -a; source .env; set +a

DB_FILE="${1:?Usage: restore.sh <db-dump.sql.gz> [storage.tar.gz]}"
STORAGE_FILE="${2:-}"
[ -f "$DB_FILE" ] || { echo "Not found: $DB_FILE" >&2; exit 1; }
gzip -t "$DB_FILE"

echo "This REPLACES the current database '$DB_DATABASE' with $DB_FILE."
read -r -p "Type the database name to continue: " CONFIRM
[ "$CONFIRM" = "$DB_DATABASE" ] || { echo "Cancelled."; exit 1; }

echo "==> Stopping workers and scheduler"
docker compose stop campaign-worker webhook-worker scheduler

echo "==> Restoring database"
docker compose exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" mysql \
  mysql -uroot -e "DROP DATABASE IF EXISTS \`$DB_DATABASE\`; CREATE DATABASE \`$DB_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$DB_FILE" | docker compose exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" mysql mysql -uroot "$DB_DATABASE"

if [ -n "$STORAGE_FILE" ]; then
  echo "==> Restoring private storage"
  docker compose exec -T backend sh -c 'rm -rf /var/www/html/storage/app/* && tar -C /var/www/html/storage -xzf -' < "$STORAGE_FILE"
fi

echo "==> Applying any newer migrations and restarting"
docker compose run --rm --no-deps -T backend php artisan migrate --force
docker compose start campaign-worker webhook-worker scheduler
echo "Restore complete."
