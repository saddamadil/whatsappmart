#!/usr/bin/env bash
# Run the automated test suite inside the dev backend image against a throwaway MySQL database.
# Never sends real WhatsApp messages: tests use mocked HTTP responses.
set -euo pipefail
cd "$(dirname "$0")/../.."
COMPOSE="docker compose -f docker-compose.yml -f docker-compose.dev.yml"
$COMPOSE up -d mysql redis
$COMPOSE exec -T -e MYSQL_PWD="$(grep -E '^DB_ROOT_PASSWORD=' .env | cut -d= -f2-)" mysql \
  mysql -uroot -e "CREATE DATABASE IF NOT EXISTS wme_test; GRANT ALL ON wme_test.* TO '$(grep -E '^DB_USERNAME=' .env | cut -d= -f2-)'@'%';"
$COMPOSE run --rm --no-deps -T backend sh -c "composer install --no-interaction --no-progress && php artisan test"
(cd frontend && npm ci && npx tsc --noEmit && npm run lint && npm run build)
