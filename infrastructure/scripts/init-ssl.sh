#!/usr/bin/env bash
# First-time HTTPS certificate from Let's Encrypt (webroot challenge).
# Prerequisites: DNS A record for $DOMAIN points at this VPS; ports 80 and 443 open.
set -euo pipefail
cd "$(dirname "$0")/../.."
set -a; source .env; set +a
: "${DOMAIN:?DOMAIN is empty in .env}"
: "${CERTBOT_EMAIL:?CERTBOT_EMAIL is empty in .env}"

echo "==> Starting nginx in HTTP-only mode for the ACME challenge"
docker compose up -d nginx

docker compose run --rm certbot certonly --webroot -w /var/www/certbot \
  -d "$DOMAIN" --email "$CERTBOT_EMAIL" --agree-tos --no-eff-email --non-interactive

echo "==> Restarting nginx with HTTPS"
docker compose restart nginx
echo "HTTPS is active for https://$DOMAIN"
