#!/usr/bin/env bash
# Build and (re)start the production stack, run migrations once, restart workers gracefully.
# Run from the project root on the VPS:  infrastructure/scripts/deploy.sh
set -euo pipefail
cd "$(dirname "$0")/../.."

[ -f .env ] || { echo "Missing .env. Copy .env.example to .env and fill it in first." >&2; exit 1; }
grep -qE '^APP_KEY=.+' .env || { echo "APP_KEY is empty in .env." >&2; exit 1; }
grep -qE '^WHATSAPP_HTTP_FAKE=true' .env && echo "WARNING: WHATSAPP_HTTP_FAKE=true: mock mode, nothing will be sent to WhatsApp." >&2
chmod 600 .env   # secrets: readable by the deploy user only

# Pin PHP dependencies. The first deploy resolves them once inside the build image and writes
# backend/composer.lock; commit that file so every later build installs exactly the same versions.
if [ ! -f backend/composer.lock ]; then
  echo "==> No backend/composer.lock yet: resolving dependency versions once"
  docker build --target vendor -t wme-vendor -f infrastructure/php/Dockerfile .
  docker run --rm wme-vendor cat composer.lock > backend/composer.lock
  echo "Created backend/composer.lock. Commit it to your repository."
fi

echo "==> Building images"
docker compose build --pull

echo "==> Checking dependencies for known security advisories"
docker build -q --target vendor -t wme-vendor -f infrastructure/php/Dockerfile . >/dev/null
docker run --rm wme-vendor composer audit --locked --no-dev || echo "WARNING: composer audit reported advisories (see above). Update the affected packages." >&2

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
