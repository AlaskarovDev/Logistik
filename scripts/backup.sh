#!/usr/bin/env bash
# Compressed PostgreSQL dump with 14-day retention. Scheduled daily by cron.
set -euo pipefail

APP_DIR="${APP_DIR:-/opt/qs-logistics}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/qs-logistics}"
KEEP_DAYS="${KEEP_DAYS:-14}"
cd "$APP_DIR"

set -a; source .env; set +a
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

file="$BACKUP_DIR/db-$(date +%Y%m%d-%H%M%S).sql.gz"
docker compose exec -T db pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" --no-owner | gzip -9 > "$file"
chmod 600 "$file"

find "$BACKUP_DIR" -name 'db-*.sql.gz' -mtime +"$KEEP_DAYS" -delete
echo "backup: $file ($(du -h "$file" | cut -f1))"
