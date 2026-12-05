#!/bin/sh
# Runs before every backend role. Caches config/routes/events in production so each
# container starts from the same compiled configuration. Migrations are NOT run here:
# infrastructure/scripts/deploy.sh runs them once, before workers restart.
set -e

if [ -z "${APP_KEY:-}" ]; then
  echo "APP_KEY is not set. Generate one with: docker compose run --rm backend php artisan key:generate --show" >&2
  exit 1
fi

if [ "${APP_ENV:-production}" = "production" ]; then
  php artisan config:cache >/dev/null
  php artisan route:cache >/dev/null
  php artisan event:cache >/dev/null
fi

exec "$@"
