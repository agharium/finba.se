# syntax=docker/dockerfile:1.7

# -----------------------------------------------------------------------------
# Stage 1: frontend assets
# -----------------------------------------------------------------------------
FROM node:24-bookworm-slim AS frontend

WORKDIR /app

COPY package.json package-lock.json .npmrc ./
RUN npm ci --include=optional --ignore-scripts

COPY vite.config.js postcss.config.js ./
COPY resources ./resources
COPY public ./public

RUN npm run build

FROM composer:2 AS composer

# Use the same PHP version and extensions for Composer and the runtime.
FROM dunglas/frankenphp:1-php8.4 AS php-base

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
    && install-php-extensions \
        bcmath \
        exif \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        pdo_sqlite \
        pgsql \
        redis \
        sqlite3 \
        zip \
    && rm -rf /var/lib/apt/lists/*

FROM php-base AS vendor

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts \
    && composer check-platform-reqs --no-dev

COPY . .
RUN mkdir -p storage/framework/views \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --no-dev --no-interaction

FROM php-base AS runtime

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/99-finba.ini"
COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/finba-entrypoint

RUN chmod +x /usr/local/bin/finba-entrypoint \
    && addgroup --system --gid 10001 finba \
    && adduser --system --uid 10001 --ingroup finba --home /home/finba finba \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R finba:finba /data/caddy /config/caddy

COPY --from=vendor --chown=finba:finba /app /app
COPY --from=frontend --chown=finba:finba /app/public/build /app/public/build

RUN mkdir -p \
        storage/framework/cache/data \
        storage/framework/cache/sushi \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        storage/app/private \
        bootstrap/cache \
    && chown -R finba:finba storage bootstrap/cache \
    && test -f resources/data/country-currencies.php \
    && rm -f .env .env.* \
    && rm -rf tests node_modules

USER finba

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=info \
    PORT=8080 \
    SERVER_NAME=:8080 \
    CADDY_GLOBAL_OPTIONS="auto_https off" \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT}/up" || exit 1

ENTRYPOINT ["/usr/local/bin/finba-entrypoint"]

CMD []
