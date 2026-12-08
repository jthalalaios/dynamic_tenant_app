# syntax=docker/dockerfile:1.7
#
# Development image of the Laravel app (docker-compose.yml): PHP 8.6 FPM on Debian 13 "trixie".
# The code is bind-mounted over /var/www/html at runtime; the image still carries a vendor/ so
# it also boots without one on the host. Production uses deploy/docker/app.Dockerfile (Alpine).
ARG PHP_IMAGE=php:8.6.0-fpm-trixie
ARG COMPOSER_IMAGE=composer/composer:2.11.3-bin
# PIE (PHP Installer for Extensions): PHP 8.6 images no longer ship PECL
ARG PIE_IMAGE=ghcr.io/php/pie:1.6.1-bin

FROM ${COMPOSER_IMAGE} AS composer
FROM ${PIE_IMAGE} AS pie

# =========================
# PHP + extensions (shared by both stages below)
# =========================
FROM ${PHP_IMAGE} AS php-base

# Same extension set as the production image:
#   mbstring   required by Laravel; no longer compiled into the PHP 8.6 base images
#   pdo_pgsql  PostgreSQL          bcmath, intl, zip   framework / packages
#   pcntl      queue worker signals (graceful stop)
#   ev         Reverb's epoll event loop (stream_select stops at 1,024 sockets)
#   gd, exif   uploaded images: decode, auto-orient (EXIF), resize and re-encode to WebP
# Redis is spoken by predis/predis (REDIS_CLIENT=predis): no stable phpredis release builds on
# PHP 8.6 yet (6.3.0 fails, 6.4.0 is still an RC). Once 6.4.0 is stable it can come back with
# `pie install phpredis/phpredis:^6.4` and REDIS_CLIENT=phpredis.
# Build-only packages are purged in the same layer; the runtime libraries they pulled in stay.
# PIE fetches the extension sources from GitHub (pass a GITHUB_TOKEN secret if rate limited).
COPY --from=pie /pie /usr/local/bin/pie
RUN --mount=type=secret,id=github_token,required=false \
    set -eux; \
    if [ -s /run/secrets/github_token ]; then export GITHUB_TOKEN="$(cat /run/secrets/github_token)"; fi; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        git unzip \
        libonig5 libpq5 libicu76 libzip5 libjpeg62-turbo libpng16-16t64 libwebp7 \
        libonig-dev libpq-dev libicu-dev libzip-dev libjpeg62-turbo-dev libpng-dev libwebp-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" mbstring pdo_pgsql bcmath intl pcntl zip gd exif; \
    pie install --no-interaction osmanov/pecl-ev:^1.3; \
    # Keep every shared library the compiled extensions link against (e.g. gd -> libwebpdemux),
    # whichever package ships it, before the -dev packages and their dependencies are purged
    find /usr/local/lib/php/extensions -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) next; gsub("^/(usr/)?", "", so); print "*" so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual > /dev/null; \
    apt-get purge -y --auto-remove libonig-dev libpq-dev libicu-dev libzip-dev libjpeg62-turbo-dev libpng-dev libwebp-dev; \
    rm -rf /var/lib/apt/lists/* /root/.pie /root/.cache; \
    # an extension that fails to load is only a startup warning: fail the build on it
    if php -m 2>&1 | grep -qi 'warning'; then php -m; exit 1; fi; \
    for ext in mbstring pdo_pgsql bcmath intl pcntl zip gd exif ev; do php -m | grep -qix "$ext"; done; \
    # every format the upload pipeline decodes or encodes must be compiled into GD
    php -r 'foreach (["imagecreatefromjpeg", "imagecreatefrompng", "imagecreatefromwebp", "imagecreatefromgif", "imagewebp"] as $f) { if (! function_exists($f)) { fwrite(STDERR, "gd lacks $f\n"); exit(1); } }'

# Upload / memory limits, read from the environment when PHP (FPM or CLI) starts:
# docker-compose.yml passes them from the root .env (see UPLOAD_MAX_* there)
COPY configuration/app_conf/php/uploads.ini "$PHP_INI_DIR/conf.d/zz-uploads.ini"

COPY --from=composer /composer /usr/local/bin/composer

# =========================
# Composer dependencies (dev included: pest, pail, boost)
# =========================
FROM php-base AS vendor

WORKDIR /app
COPY laravel-app/composer.json ./
# No lock file is versioned: dependencies resolve here, to the newest versions composer.json
# allows (Composer refuses versions with known security advisories). Cached until composer.json
# changes; `docker compose build --no-cache laravel-app` picks up newer releases.
# Scripts need the application code (artisan), so they run after it is copied.
RUN composer update --prefer-dist --no-scripts --no-autoloader --no-interaction --no-progress

COPY laravel-app/ ./
RUN composer dump-autoload --optimize --no-interaction

# =========================
# Runtime
# =========================
FROM php-base

WORKDIR /var/www/html

COPY --from=vendor /app /var/www/html

# Stored uploads and pre-built caches never ship in the image
RUN set -eux; \
    rm -rf public/uploads bootstrap/cache/*.php; \
    mkdir -p storage/framework/views storage/framework/cache storage/framework/sessions \
             storage/logs storage/app/public bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod -R 775 storage bootstrap/cache; \
    echo "sys_temp_dir=/tmp" > "$PHP_INI_DIR/conf.d/temp.ini"

COPY --chmod=0755 configuration/app_conf/entrypoint.sh /usr/local/bin/entrypoint.sh

EXPOSE 9000

ENTRYPOINT ["entrypoint.sh"]
