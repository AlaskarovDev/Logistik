#!/usr/bin/env bash
# Pull the latest main branch and roll the stack forward.
# Runs on the server (manually or from GitHub Actions over SSH).
set -euo pipefail

APP_DIR="${APP_DIR:-/opt/qs-logistics}"
BRANCH="${BRANCH:-main}"
cd "$APP_DIR"

echo "==> Fetching $BRANCH"
git fetch --quiet origin "$BRANCH"
git reset --hard "origin/$BRANCH"

echo "==> Building image"
docker compose build --pull app

echo "==> Backing up database before migrating"
./scripts/backup.sh || echo "warning: backup failed (first deploy?)"

echo "==> Starting services"
docker compose up -d --remove-orphans

echo "==> Waiting for app"
for i in $(seq 1 30); do
  if docker compose exec -T app php artisan --version >/dev/null 2>&1; then break; fi
  sleep 2
done

docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan permissions:sync
docker compose exec -T app php artisan optimize:clear >/dev/null
docker compose exec -T app php artisan optimize
docker compose exec -T app php artisan filament:optimize >/dev/null 2>&1 || true
docker compose exec -T app php artisan storage:link >/dev/null 2>&1 || true
docker compose restart queue scheduler

echo "==> Health check"
curl -fsS "http://127.0.0.1:${APP_PORT:-8090}/up" >/dev/null && echo "OK: $(git log -1 --format='%h %s')"
