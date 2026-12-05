# syntax=docker/dockerfile:1.7
# Laravel backend image. One image runs four roles (php-fpm, two Horizon pools, scheduler);
# docker-compose.yml chooses the command for each service.

ARG PHP_VERSION=8.4

FROM php:${PHP_VERSION}-fpm-alpine AS base
RUN set -eux; \
    apk add --no-cache icu-libs libzip fcgi tzdata; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev linux-headers; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip pcntl bcmath opcache; \
    pecl install redis; docker-php-ext-enable redis; \
    apk del .build-deps; rm -rf /tmp/pear
COPY infrastructure/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY infrastructure/php/www.conf /usr/local/etc/php-fpm.d/zz-www.conf
COPY infrastructure/php/docker-entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint
WORKDIR /var/www/html

# ---- Composer dependencies (production, no dev packages) ----
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY backend/composer.json backend/composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY backend/ ./
RUN rm -f composer.dev.json composer.dev.lock && composer dump-autoload --no-dev --optimize --classmap-authoritative

# ---- Development image: dev dependencies, code bind-mounted by docker-compose.dev.yml ----
FROM base AS dev
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]

# ---- Production image ----
FROM base AS production
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY infrastructure/php/opcache-prod.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html
RUN set -eux; \
    rm -f .env; \
    mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
