# syntax=docker/dockerfile:1.7

# Pinned toolchain images. Versions are recorded in docs/POC.md and compose files.
FROM composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS composer-bin
FROM ghcr.io/roadrunner-server/roadrunner:3.5.0@sha256:74404eaea8961540c02a686447b82ff49a4bfa3e7489a53b32688947526c648e AS rr-bin
FROM php:8.4.27-cli-bookworm@sha256:b3e907a1108629c562c4bb313ce3449e34d49991f6bb2487913f6146f47200fe AS php-base

# composer_auth is an optional BuildKit secret containing COMPOSER_AUTH JSON.
# CI passes it to avoid unauthenticated GitHub API downloads during composer install.

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer-home

RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 10001 app \
    && useradd --uid 10001 --gid app --home-dir /app --shell /usr/sbin/nologin app \
    && mkdir -p /app/var/cache /app/var/log /tmp/app \
    && chown -R app:app /app

WORKDIR /app

# Build dependencies and extensions are confined to build stages.
FROM php-base AS php-builder
RUN apt-get update \
    && apt-get install -y --no-install-recommends $PHPIZE_DEPS unzip git \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql pcntl sockets
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer

FROM php-builder AS vendor-prod
WORKDIR /app
COPY composer.json composer.lock ./
# The secret is optional so local builds keep working without a GitHub token.
RUN --mount=type=cache,target=/tmp/composer-cache \
    --mount=type=secret,id=composer_auth \
    if [ -s /run/secrets/composer_auth ]; then \
        export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; \
    fi; \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
      --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

FROM php-builder AS app-prod
WORKDIR /app
COPY --from=vendor-prod /app/vendor ./vendor
COPY composer.json composer.lock ./
COPY bin ./bin
COPY config ./config
COPY migrations ./migrations
COPY public ./public
COPY src ./src
COPY templates ./templates
COPY docker ./docker
COPY openapi ./openapi
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction --no-scripts

FROM php-builder AS vendor-dev
WORKDIR /app
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    --mount=type=secret,id=composer_auth \
    if [ -s /run/secrets/composer_auth ]; then \
        export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; \
    fi; \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
      --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

FROM php-builder AS app-dev
WORKDIR /app
COPY --from=vendor-dev /app/vendor ./vendor
COPY . .
RUN composer dump-autoload --dev --classmap-authoritative --no-interaction --no-scripts

FROM php-base AS runtime-base
RUN apt-get update \
    && apt-get install -y --no-install-recommends procps \
    && rm -rf /var/lib/apt/lists/*
COPY --from=php-builder /usr/local/lib/php/extensions /usr/local/lib/php/extensions
COPY --from=php-builder /usr/local/etc/php/conf.d /usr/local/etc/php/conf.d
COPY --from=rr-bin /usr/bin/rr /usr/local/bin/rr
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod 0755 /usr/local/bin/app-entrypoint /usr/local/bin/rr
USER app
ENTRYPOINT ["/usr/local/bin/app-entrypoint"]
CMD ["http"]

FROM runtime-base AS runtime-prod
COPY --chown=app:app --from=app-prod /app /app
ENV APP_ENV=prod \
    APP_DEBUG=0

FROM runtime-base AS dev
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
COPY --chown=app:app --from=app-dev /app /app
ENV APP_ENV=dev \
    APP_DEBUG=1

# The last stage is the production image; local and test Compose builds explicitly target "dev".
FROM runtime-prod AS production
