#!/bin/sh
# Picks the HTTPS config when a certificate exists for $DOMAIN, otherwise the HTTP-only
# config (used once, so certbot can complete the ACME challenge). The official nginx
# entrypoint then renders /etc/nginx/templates/*.template with envsubst.
set -e
mkdir -p /etc/nginx/templates
if [ "${NGINX_MODE:-}" = "dev" ]; then
  cp /etc/nginx/app-templates/dev.conf.template /etc/nginx/templates/app.conf.template
elif [ -f "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" ]; then
  cp /etc/nginx/app-templates/https.conf.template /etc/nginx/templates/app.conf.template
else
  echo "No certificate for ${DOMAIN} yet: serving HTTP only until infrastructure/scripts/init-ssl.sh runs." >&2
  cp /etc/nginx/app-templates/http.conf.template /etc/nginx/templates/app.conf.template
fi
