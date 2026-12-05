FROM nginx:1.28-alpine
RUN rm -f /etc/nginx/conf.d/default.conf && mkdir -p /var/www/certbot
COPY infrastructure/nginx/nginx.conf /etc/nginx/nginx.conf
COPY infrastructure/nginx/templates/ /etc/nginx/app-templates/
COPY infrastructure/nginx/select-config.sh /docker-entrypoint.d/05-select-config.sh
RUN chmod +x /docker-entrypoint.d/05-select-config.sh
