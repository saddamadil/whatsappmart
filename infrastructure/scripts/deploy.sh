#!/usr/bin/env bash
# Build and (re)start the production stack, run migrations once, restart workers gracefully.
# Run from the project root on the VPS:  infrastructure/scripts/deploy.sh
set -euo pipefail
cd "$(dirname "$0")/../.."

[ -f .env ] || { echo "Missing .env. Copy .env.example to .env and fill it in first." >&2; exit 1; }
grep -qE '^APP_KEY=.+' .env || { echo "APP_KEY is empty in .env." >&2; exit 1; }

echo "==> Building images"
docker compose build --pull

echo "==> Starting database and Redis"
docker compose up -d mysql redis

echo "==> Running database migrations"
docker compose run --rm --no-deps -T backend php artisan migrate --force

echo "==> Starting application"
docker compose up -d --remove-orphans

echo "==> Asking Horizon workers to finish current jobs and restart on the new code"
docker compose exec -T campaign-worker php artisan horizon:terminate || true
docker compose exec -T webhook-worker php artisan horizon:terminate || true

echo "==> Status"
docker compose ps
echo "Done. Health: https://$(grep -E '^DOMAIN=' .env | cut -d= -f2)/api/v1/health"
