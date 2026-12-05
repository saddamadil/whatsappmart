#!/usr/bin/env bash
# Consistent MySQL dump (no table locks, --single-transaction) plus private uploads/imports.
# Keeps BACKUP_RETENTION_DAYS days. Cron example (daily 02:30):
#   30 2 * * * /opt/wme/infrastructure/scripts/backup.sh >> /var/log/wme-backup.log 2>&1
# Copy BACKUP_DIR off the server too (e.g. rclone to object storage): a backup on the same disk
# does not survive losing the VPS.
set -euo pipefail
cd "$(dirname "$0")/../.."
set -a; source .env; set +a

DIR="${BACKUP_DIR:-/var/backups/wme}"
KEEP="${BACKUP_RETENTION_DAYS:-14}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$DIR"
umask 077

echo "==> Dumping database to $DIR/db-$STAMP.sql.gz"
docker compose exec -T -e MYSQL_PWD="$DB_BACKUP_PASSWORD" mysql \
  mysqldump --single-transaction --quick --routines --triggers --no-tablespaces --set-gtid-purged=OFF \
  -u"$DB_BACKUP_USERNAME" "$DB_DATABASE" | gzip -9 > "$DIR/db-$STAMP.sql.gz"
gzip -t "$DIR/db-$STAMP.sql.gz"

echo "==> Archiving private storage to $DIR/storage-$STAMP.tar.gz"
docker compose exec -T backend tar -C /var/www/html/storage -czf - app > "$DIR/storage-$STAMP.tar.gz"

sha256sum "$DIR/db-$STAMP.sql.gz" "$DIR/storage-$STAMP.tar.gz" > "$DIR/checksums-$STAMP.sha256"

echo "==> Removing backups older than $KEEP days"
find "$DIR" -type f \( -name 'db-*.sql.gz' -o -name 'storage-*.tar.gz' -o -name 'checksums-*.sha256' \) -mtime +"$KEEP" -delete

# Tell the application, so Settings > System health and the alerts know the last good backup.
docker compose exec -T backend php artisan system:backup-done >/dev/null || echo "Note: could not record the backup time in the app." >&2

echo "Backup complete: $STAMP"
