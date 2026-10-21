#!/usr/bin/env bash
# Pull the latest main branch and roll the stack forward.
# Runs on the server (manually or from GitHub Actions over SSH).
set -euo pipefail

APP_DIR="${APP_DIR:-/opt/qs-logistics}"
BRANCH="${BRANCH:-main}"
cd "$APP_DIR"

if [ "${1:-}" != "--updated" ]; then
  echo "==> Fetching $BRANCH"
  git fetch --quiet origin "$BRANCH"
  git reset --hard "origin/$BRANCH"
  # Bash reads scripts lazily: continue with the freshly pulled version of this file.
  exec "$APP_DIR/scripts/deploy.sh" --updated
fi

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

if grep -q '^SEED_DEMO_TENANT=true' .env; then
  docker compose exec -T app php artisan qsl:demo demo --if-empty || true
fi
docker compose exec -T app php artisan qsl:sync-seed-credentials || true

echo "==> Health check"
curl -fsS "http://127.0.0.1:${APP_PORT:-8090}/up" >/dev/null && echo "OK: $(git log -1 --format='%h %s')"

echo "==> Smoke tests"
smoke() { if eval "$2" >/dev/null 2>&1; then echo "SMOKE OK   $1"; else echo "SMOKE FAIL $1"; fi; }
smoke "login page"      "curl -fsS http://127.0.0.1:${APP_PORT:-8090}/app/login"
smoke "api docs"        "curl -fsS http://127.0.0.1:${APP_PORT:-8090}/docs/api"
smoke "api auth guard"  "test \"\$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:${APP_PORT:-8090}/api/v1/ping)\" = 401"
smoke "queue worker"    "docker compose ps --status running queue | grep -q queue"
smoke "scheduler"       "docker compose ps --status running scheduler | grep -q scheduler"
if docker compose ps --status running osrm 2>/dev/null | grep -q osrm; then
  smoke "osrm route"    "docker compose exec -T app curl -fsS -m 10 'http://osrm:5000/route/v1/driving/49.8671,40.4093;49.6686,40.5897?overview=false'"
  smoke "vroom solve"   "docker compose exec -T app curl -fsS -m 20 -H 'Content-Type: application/json' -d '{\"vehicles\":[{\"id\":1,\"start\":[49.85,40.38]}],\"jobs\":[{\"id\":1,\"location\":[49.86,40.40]}]}' http://vroom:3000/"
fi
docker compose ps --format '{{.Name}} {{.Status}}'
