# syntax=docker/dockerfile:1.7
# =============================================================================
# Ticketforge images.
#
#   php-base: PHP-FPM + extensions + WP-CLI (shared by every PHP target)
#   dev:      php-base + Composer + Xdebug, runs as your host UID (bind-mounted code)
#
#   vendor:   Composer dependencies (no dev packages)          \  build stages:
#   assets:   compiled blocks (npm ci && npm run build)        /  thrown away
#   app:      production PHP-FPM image, code baked in, non-root    (also runs cron)
#   web:      production Caddy image with the static files
#
#   docker build --target app -t ticketforge-app .
#   docker build --target web -t ticketforge-web .
#
# The production images contain everything needed to run: nothing is bind-mounted,
# so the exact bytes CI tested are what runs on the server.
# =============================================================================

ARG PHP_VERSION=8.4

# -----------------------------------------------------------------------------
# php-base
# -----------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-alpine AS php-base

ARG WP_CLI_VERSION=3.0.1

# install-php-extensions pulls in (and cleans up) every build dependency for us.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions bcmath exif gd intl mysqli opcache redis zip

# mariadb-client: needed by `wp db export/import`; fcgi: FPM health checks.
RUN apk add --no-cache mariadb-client fcgi less

# WP-CLI, pinned to a release and verified against its published SHA-512.
RUN set -eux; \
	curl -fsSL -o /usr/local/bin/wp "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"; \
	curl -fsSL -o /tmp/wp.sha512 "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar.sha512"; \
	echo "$(cat /tmp/wp.sha512)  /usr/local/bin/wp" | sha512sum -c -; \
	chmod +x /usr/local/bin/wp; rm /tmp/wp.sha512

# PHP + PHP-FPM configuration shared by all environments.
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-ticketforge.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-ticketforge.conf
# We always run FPM as a non-root user, so the pool's user/group lines only produce warnings.
RUN sed -i -e '/^user = /d' -e '/^group = /d' /usr/local/etc/php-fpm.d/www.conf

ENV WP_CLI_CACHE_DIR=/tmp/wp-cli-cache \
	COMPOSER_HOME=/tmp/composer
WORKDIR /var/www/html

# -----------------------------------------------------------------------------
# dev: local development (source code is bind-mounted, not copied)
# -----------------------------------------------------------------------------
FROM php-base AS dev

ARG UID=1000
ARG GID=1000

RUN install-php-extensions xdebug
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php/dev.ini /usr/local/etc/php/conf.d/zz-ticketforge-dev.ini

# Give www-data the same UID/GID as you, so files created in the container
# (composer install, uploads, generated files) belong to you on the host.
RUN apk add --no-cache --virtual .shadow shadow \
	&& groupmod -o -g "${GID}" www-data \
	&& usermod -o -u "${UID}" -g "${GID}" www-data \
	&& apk del .shadow

USER www-data

# -----------------------------------------------------------------------------
# vendor: PHP dependencies, WordPress core and third-party plugins via Composer
# -----------------------------------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app

# Dependencies first, source later: this layer is reused until composer.lock changes.
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
	COMPOSER_CACHE_DIR=/tmp/composer-cache \
	composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist

COPY config/ config/
COPY web/ web/
# An authoritative classmap: the autoloader never touches the filesystem to find a class.
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# -----------------------------------------------------------------------------
# assets: compiled block JavaScript and CSS
# -----------------------------------------------------------------------------
FROM node:24-alpine AS assets
WORKDIR /app

COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit --no-fund

COPY web/app/plugins/ticketforge/blocks/ web/app/plugins/ticketforge/blocks/
RUN npm run build

# -----------------------------------------------------------------------------
# app: production PHP-FPM
# -----------------------------------------------------------------------------
FROM php-base AS app

COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zz-ticketforge-prod.ini

# Code is owned by root and read-only for www-data: even if an attacker gets PHP to run
# their code, it can't modify the application. Only uploads are writable.
COPY --from=vendor /app/vendor/ vendor/
COPY --from=vendor /app/config/ config/
COPY --from=vendor /app/web/ web/
COPY --from=assets /app/web/app/plugins/ticketforge/build/ web/app/plugins/ticketforge/build/
COPY wp-cli.yml ./
COPY docker/cron/run.sh docker/cron/run.sh

# The Redis object-cache drop-in, from the exact plugin version Composer installed.
RUN cp web/app/plugins/redis-cache/includes/object-cache.php web/app/object-cache.php \
	&& mkdir -p web/app/uploads \
	&& chown www-data:www-data web/app/uploads

ARG VERSION=dev
LABEL org.opencontainers.image.title="ticketforge-app" \
	org.opencontainers.image.description="Ticketforge PHP-FPM application" \
	org.opencontainers.image.version="${VERSION}" \
	org.opencontainers.image.licenses="MIT"
ENV APP_VERSION=${VERSION}

USER www-data
EXPOSE 9000

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
	CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong || exit 1

# -----------------------------------------------------------------------------
# web: production Caddy (TLS, static files, FastCGI to app)
# -----------------------------------------------------------------------------
FROM caddy:2-alpine AS web

COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile
# Caddy serves CSS, JS and images itself and needs to see that PHP files exist to route
# them to PHP-FPM. It never executes them, so copying the whole web root is safe.
COPY --from=app /var/www/html/web/ /var/www/html/web/

ARG VERSION=dev
LABEL org.opencontainers.image.title="ticketforge-web" \
	org.opencontainers.image.description="Ticketforge Caddy web server" \
	org.opencontainers.image.version="${VERSION}" \
	org.opencontainers.image.licenses="MIT"

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
	CMD wget -q --spider http://127.0.0.1:2019/config/ || exit 1
