#!/usr/bin/env bash
# Renew certificates that expire within 30 days, then reload nginx.
# Add to root's crontab:  17 3 * * * /opt/wme/infrastructure/scripts/renew-ssl.sh >> /var/log/wme-ssl.log 2>&1
set -euo pipefail
cd "$(dirname "$0")/../.."
docker compose run --rm certbot renew --webroot -w /var/www/certbot --quiet
docker compose exec -T nginx nginx -s reload
