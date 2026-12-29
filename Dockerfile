# One image, several roles: docker/entrypoint.sh <web|reverb|queue|scheduler|all|migrate> (all = everything in one container, for Render)

# 1. PHP deps (no dev)
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --ignore-platform-reqs --prefer-dist
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts --ignore-platform-reqs

# 2. Frontend build. Needs PHP: the Vite wayfinder plugin runs `php artisan wayfinder:generate`.
# Fonts are fetched from Bunny during this build, so it needs network.
FROM php:8.4-cli-alpine AS assets
RUN apk add --no-cache nodejs npm
WORKDIR /app
COPY --from=vendor /app .
# VITE_* are baked into the JS bundle at build time (Dokploy: Build Args).
ARG VITE_APP_NAME="Maple POS"
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ENV VITE_APP_NAME=$VITE_APP_NAME VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME
RUN npm ci --fetch-retries=5 --fetch-retry-mintimeout=5000 && npm run build

# 3. Runtime
FROM php:8.4-fpm-alpine
COPY --from=ghcr.io/mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apk add --no-cache nginx su-exec supervisor \
    && chown -R www-data:www-data /var/lib/nginx \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && install-php-extensions pdo_pgsql intl gd pcntl opcache zip
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/fpm-pool.conf /usr/local/etc/php-fpm.d/zzz-listen.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /entrypoint.sh
WORKDIR /var/www/html
COPY --from=vendor /app .
COPY --from=assets /app/public/build public/build
RUN rm -rf docs tests .superpowers \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && ln -s /var/www/html/storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x /entrypoint.sh
EXPOSE 8080 8081
# Only the web role serves HTTP ($PORT, default 8080); the entrypoint writes the role, so reverb/queue/scheduler report healthy without a Dokploy override.
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD [ "$(cat /tmp/role 2>/dev/null)" != web ] || wget -q -O /dev/null "http://127.0.0.1:${PORT:-8080}/up" || exit 1
ENTRYPOINT ["/entrypoint.sh"]
CMD ["web"]
