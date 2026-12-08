# syntax=docker/dockerfile:1.7
#
# Production image of the Laravel app. One image, several roles (chosen by the container args):
#   php-fpm -F                    API (behind the nginx sidecar)        default
#   php artisan app:deploy        release step: migrations, once across replicas (init container)
#   php artisan queue:work …      queue workers
#   php artisan schedule:work     scheduler
#   php artisan reverb:start      websocket server (Redis pub/sub between replicas)
#
# Build from the repository root:
#   docker build -f deploy/docker/app.Dockerfile -t laravel-vue/app:<tag> .
#
# Nothing environment specific is baked in: config comes from env vars / Secrets at runtime,
# config/route/view caches are built when the container starts (deploy/docker/app-entrypoint.sh).

# Alpine (musl): ~5x smaller than the Debian variant, and a smaller attack surface.
# www-data is uid/gid 82 here (Debian: 33); the Kubernetes manifests run as 82 accordingly.
ARG PHP_IMAGE=php:8.6.0-fpm-alpine3.24
ARG COMPOSER_IMAGE=composer/composer:2.11.3-bin
# PIE (PHP Installer for Extensions): PHP 8.6 images no longer ship PECL
ARG PIE_IMAGE=ghcr.io/php/pie:1.6.1-bin

FROM ${COMPOSER_IMAGE} AS composer
FROM ${PIE_IMAGE} AS pie

# ----------------------------------------------------------------- PHP + extensions
FROM ${PHP_IMAGE} AS php-base

# Build deps live in a virtual package removed in the same layer; scanelf then keeps exactly the
# shared libraries the compiled extensions link against (the docker-library Alpine pattern).
#   mbstring  required by Laravel; no longer compiled into the PHP 8.6 base images
#   ev        epoll event loop for Reverb (stream_select stops at 1024 sockets), built by PIE
#   gd, exif  uploaded images: decode, auto-orient, resize and re-encode to WebP
# Redis is spoken by predis/predis (REDIS_CLIENT=predis): no stable phpredis release builds on
# PHP 8.6 yet (6.3.0 fails, 6.4.0 is an RC). PIE fetches sources from GitHub; if rate limited,
# build with `--secret id=github_token,env=GITHUB_TOKEN`.
COPY --from=pie /pie /usr/local/bin/pie
RUN --mount=type=secret,id=github_token,required=false \
    set -eux; \
    if [ -s /run/secrets/github_token ]; then export GITHUB_TOKEN="$(cat /run/secrets/github_token)"; fi; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS oniguruma-dev postgresql-dev icu-dev libzip-dev linux-headers git unzip \
        libjpeg-turbo-dev libpng-dev libwebp-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" mbstring pdo_pgsql bcmath intl pcntl zip gd exif; \
    pie install --no-interaction osmanov/pecl-ev:^1.3; \
    rm -rf /root/.pie /root/.cache /usr/local/bin/pie; \
    runDeps="$( \
        scanelf --needed --nobanner --format '%n#p' --recursive /usr/local \
            | tr ',' '\n' | sort -u \
            | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
    )"; \
    # icu-data-full: Alpine's ICU ships English-only locale data; the app also speaks Greek.
    # fcgi (cgi-fcgi): lets the liveness probe ask PHP-FPM itself for /fpm-ping
    apk add --no-cache $runDeps icu-data-full fcgi; \
    apk del --no-network .build-deps; \
    for ext in mbstring pdo_pgsql bcmath intl pcntl zip gd exif ev; do php -m | grep -qix "$ext"; done; \
    php -r 'foreach (["imagecreatefromjpeg", "imagecreatefrompng", "imagecreatefromwebp", "imagecreatefromgif", "imagewebp"] as $f) { if (! function_exists($f)) { fwrite(STDERR, "gd lacks $f\n"); exit(1); } }'; \
    # an extension that fails to load is only a startup warning: fail the build on it
    if php -m 2>&1 | grep -qi 'warning'; then php -m; exit 1; fi; \
    php -r 'exit(\IntlDateFormatter::create("el_GR", 1, 0)->format(0) === \IntlDateFormatter::create("en_US", 1, 0)->format(0) ? 1 : 0);'

COPY deploy/docker/php/app.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY deploy/docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# ----------------------------------------------------------------- composer dependencies
FROM php-base AS vendor

COPY --from=composer /composer /usr/bin/composer
WORKDIR /app
COPY laravel-app/composer.json ./
# No lock file is versioned: every build resolves composer.json to the newest allowed versions
# (Composer refuses versions with known advisories), and the audit fails the build if anything
# installed has one. The resolved composer.lock stays in the image as the record of this build.
# No scripts yet: they need the application code (artisan); cached until composer.json changes,
# so release builds should use --no-cache (or --pull) to pick up new patch releases
RUN composer update --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress \
    && composer audit --no-dev --abandoned=report --no-interaction

COPY laravel-app/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction \
    && rm -f bootstrap/cache/*.php

# ----------------------------------------------------------------- runtime
FROM php-base AS runtime

WORKDIR /var/www/html

COPY --from=vendor --chown=root:root /app /var/www/html
COPY --chmod=0755 deploy/docker/app-entrypoint.sh /usr/local/bin/app-entrypoint

# The code is read-only for the runtime user; only storage/ and bootstrap/cache/ are written
# (emptyDir volumes in Kubernetes, so the root filesystem can be mounted read-only)
RUN set -eux; \
    rm -rf storage/logs/* storage/framework/cache/* storage/framework/sessions/* storage/framework/views/* public/storage; \
    chown -R 82:82 storage bootstrap/cache; \
    chmod -R ug+rwX,o-rwx storage bootstrap/cache

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PHP_FPM_MAX_CHILDREN=16

# www-data (Alpine uid 82), numeric so Kubernetes can verify runAsNonRoot
USER 82:82

EXPOSE 9000 8080
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm", "-F"]
