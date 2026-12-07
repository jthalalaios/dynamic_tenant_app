#!/bin/sh
# Development entrypoint of the API containers (docker-compose.yml, `laravel-app`, API_REPLICAS).
#
# Boot: permissions → [release, once across replicas] → PHP-FPM.
# The release (vendor, Passport keys, migrations, permissions, first-boot seed, Passport client)
# runs under an exclusive flock on the shared bind mount, so replicas starting together never
# race: the first one does the work, the others wait for it and find nothing left to do.
# The queue worker, scheduler and Reverb are separate compose services (as in Kubernetes),
# so each process is restarted on its own if it dies.
#
# Every artisan call runs as www-data so files it writes (compiled views, caches, logs) stay
# writable by PHP-FPM. Steps that must succeed fail the container instead of being skipped.
set -eu

APP_DIR="/var/www/html"
cd "$APP_DIR"

log() { echo "[entrypoint] $*"; }

is_root() { [ "$(id -u)" -eq 0 ]; }

# Run a command as www-data when we are root (bind mounts keep host ownership otherwise)
as_app() {
  if is_root; then
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
  else
    "$@"
  fi
}

artisan() { as_app php artisan "$@"; }

# Composer runs as the owner of the bind-mounted code, so vendor/ and composer.lock stay owned by
# the host user (not root, not www-data)
as_owner() {
  owner="$(stat -c '%u:%g' "$APP_DIR")"
  if is_root && [ "${owner%%:*}" != "0" ]; then
    setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups \
      env HOME=/tmp COMPOSER_HOME=/tmp/composer "$@"
  else
    COMPOSER_HOME=/tmp/composer "$@"
  fi
}

# Compose does not pass APP_ENV; fall back to the app's .env, then "production"
if [ -z "${APP_ENV:-}" ] && [ -f "$APP_DIR/.env" ]; then
  APP_ENV=$(sed -n 's/^APP_ENV=//p' "$APP_DIR/.env" | tail -n 1 | tr -d '"'"'"'\r')
fi
APP_ENV=${APP_ENV:-production}
export APP_ENV
log "APP_ENV=$APP_ENV ($(php -r 'echo PHP_VERSION;'))"

# ---------------------------------------------------------------- permissions
if is_root; then
  chmod 1777 /tmp
  mkdir -p storage/framework/views storage/framework/cache storage/framework/sessions \
           storage/logs storage/app/public bootstrap/cache
  chown -R www-data:www-data storage bootstrap/cache
  chmod -R 775 storage bootstrap/cache
fi

release() {
  # ------------------------------------------------------------------- vendor
  # composer.lock is not versioned: it is resolved here, from composer.json, the first time the
  # stack starts (or whenever it is deleted), together with vendor/. Delete composer.lock and
  # restart to move to the newest versions composer.json allows.
  # Scripts are skipped: they would run as the host user, who cannot write bootstrap/cache;
  # package discovery runs as www-data right after.
  if [ ! -f vendor/autoload.php ] || [ ! -f composer.lock ]; then
    log "Resolving composer dependencies (composer.lock missing or vendor/ incomplete)..."
    if [ "$APP_ENV" = "production" ]; then
      as_owner composer update --no-dev --prefer-dist --optimize-autoloader --no-scripts --no-interaction --no-progress
    else
      # non-production environments need dev packages such as pail / pest
      as_owner composer update --prefer-dist --optimize-autoloader --no-scripts --no-interaction --no-progress
    fi
    artisan package:discover --ansi > /dev/null
  fi

  # Stale caches from the host or a previous boot would hide config/route changes
  rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php bootstrap/cache/events.php

  # ------------------------------------------------------------- passport keys
  # One key pair for every replica (shared bind mount): a token signed by one is valid on all
  if [ ! -f storage/oauth-private.key ] || [ ! -f storage/oauth-public.key ]; then
    log "Generating Passport keys..."
    artisan passport:keys --force
  fi
  # Passport rejects overly permissive key files
  for key in storage/oauth-private.key storage/oauth-public.key; do
    chmod 600 "$key"
    if is_root; then chown www-data:www-data "$key"; fi
  done

  # ---------------------------------------------------------- wait for the DB
  # depends_on: service_healthy covers compose, but not restarts or external databases
  db_php='require "vendor/autoload.php"; $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'

  tries=0
  until as_app php -r "$db_php Illuminate\Support\Facades\DB::connection()->getPdo();" > /dev/null 2>&1; do
    tries=$((tries + 1))
    if [ "$tries" -ge 30 ]; then
      log "Database still unreachable after $tries attempts, giving up:"
      as_app php -r "$db_php Illuminate\Support\Facades\DB::connection()->getPdo();" || true
      exit 1
    fi
    log "Waiting for the database ($tries/30)..."
    sleep 2
  done

  # ------------------------------------------------------------------ release
  # The same release step as Kubernetes: migrate (every boot) → sync permissions →
  # seed when the database is new → ensure the Passport personal access client
  log "Running app:deploy (migrations, permissions, first-boot seed)..."
  artisan app:deploy --seed --no-interaction

  if [ "${RUN_SEEDERS:-false}" = "true" ]; then
    log "RUN_SEEDERS=true: seeding database..."
    artisan db:seed --force --no-interaction
  fi

  # -------------------------------------------------------------------- caches
  if [ "$APP_ENV" = "production" ]; then
    log "Caching config, routes, events and views..."
    artisan optimize --no-interaction
  else
    # Development: no file caches, so edits to config/routes/.env apply immediately.
    # (Not optimize:clear: that would also flush the shared Redis cache other replicas use.)
    artisan config:clear > /dev/null
    artisan route:clear > /dev/null
    artisan event:clear > /dev/null
    artisan view:clear > /dev/null
  fi

  if [ ! -L public/storage ]; then
    rm -rf public/storage
    artisan storage:link
  fi
}

# ------------------------------------------------------------ release, once at a time
# flock on a file in the shared bind mount works across containers (same host kernel and inode)
LOCK_FILE="storage/framework/cache/release.lock"
log "Waiting for the release lock..."
exec 9> "$LOCK_FILE"
flock 9
release
flock -u 9
exec 9>&-

log "Starting PHP-FPM..."
exec php-fpm -F
