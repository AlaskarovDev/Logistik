#!/usr/bin/env bash
# Nightly backup: PostgreSQL dump and uploaded files (delivery photos, signatures,
# vehicle documents). Scheduled by cron.
#
# Copies on the same server do not survive losing it. Set BACKUP_REMOTE in .env
# to an rsync target on another machine (user@host:/path, SSH key login) and every
# backup is copied there too. BACKUP_REMOTE_PORT defaults to 22.
set -euo pipefail

APP_DIR="${APP_DIR:-/opt/qs-logistics}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/qs-logistics}"
KEEP_DAYS="${KEEP_DAYS:-14}"
KEEP_FILES_DAYS="${KEEP_FILES_DAYS:-3}"
cd "$APP_DIR"

# Only what is needed: the values in .env are not all valid shell.
env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }
DB_USERNAME="$(env_value DB_USERNAME)"
DB_DATABASE="$(env_value DB_DATABASE)"
BACKUP_REMOTE="${BACKUP_REMOTE:-$(env_value BACKUP_REMOTE || true)}"
BACKUP_REMOTE_PORT="${BACKUP_REMOTE_PORT:-$(env_value BACKUP_REMOTE_PORT || true)}"

umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
stamp="$(date +%Y%m%d-%H%M%S)"

# Written under a temporary name first: a broken dump never looks like a good one.
file="$BACKUP_DIR/db-$stamp.sql.gz"
docker compose exec -T db pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" --no-owner | gzip -9 > "$file.part"
gzip -t "$file.part"
mv "$file.part" "$file"
echo "backup: $file ($(du -h "$file" | cut -f1))"

files="$BACKUP_DIR/files-$stamp.tar.gz"
# tar exits with 1 when a file changes while it is read; the archive is still usable.
docker compose exec -T app tar -C /var/www/html/storage -czf - app > "$files.part" || [ $? -eq 1 ]
gzip -t "$files.part"
mv "$files.part" "$files"
echo "backup: $files ($(du -h "$files" | cut -f1))"

find "$BACKUP_DIR" -name '*.part' -mmin +120 -delete
find "$BACKUP_DIR" -name 'db-*.sql.gz' -mtime +"$KEEP_DAYS" -delete
find "$BACKUP_DIR" -name 'files-*.tar.gz' -mtime +"$KEEP_FILES_DAYS" -delete

if [ -n "$BACKUP_REMOTE" ]; then
  # No --delete: the remote keeps its own history even if this server is emptied.
  rsync -a --ignore-existing --exclude='*.part' -e "ssh -p ${BACKUP_REMOTE_PORT:-22} -o BatchMode=yes" "$BACKUP_DIR/" "$BACKUP_REMOTE/"
  echo "backup: copied to $BACKUP_REMOTE"
else
  echo "backup: WARNING no off-site copy (BACKUP_REMOTE is not set)"
fi
