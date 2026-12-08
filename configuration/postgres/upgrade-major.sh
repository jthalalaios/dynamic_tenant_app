#!/usr/bin/env bash
# Moves the compose PostgreSQL volume to the major version in docker-compose.yml (19) by
# dump and restore. Needed once when a volume still holds data of an older major: the new
# image refuses to start on it ("there appears to be PostgreSQL data in ...").
#
#   configuration/postgres/upgrade-major.sh [old-image]      default: postgres:18.7-alpine3.24
#
# 1. stops the stack, 2. dumps the app database with the old server, 3. checks the dump,
# 4. removes the old data directory, 5. starts the new server and restores, 6. starts the stack.
# The dump is kept in backups/ (git-ignored) until you delete it.
set -euo pipefail
cd "$(dirname "$0")/../.."

OLD_IMAGE=${1:-postgres:18.7-alpine3.24}
VOLUME=${PG_VOLUME:-postgres-data-logs}
TMP=pg-upgrade-old

env_value() { sed -n "s/^$1=//p" .env | tail -n 1 | tr -d '\r'; }
DB=$(env_value POSTGRES_DB_DATABASE)
USER_NAME=$(env_value POSTGRES_DB_USERNAME)
NEW_MAJOR=$(docker compose config --images | sed -n 's/^postgres:\([0-9]*\)\..*/\1/p' | head -n 1)
OLD_MAJOR=$(echo "$OLD_IMAGE" | sed -n 's/^postgres:\([0-9]*\).*/\1/p')

log() { printf '\n==> %s\n' "$*"; }
in_volume() { docker run --rm -v "$VOLUME:/var/lib/postgresql" "$OLD_IMAGE" sh -c "$1"; }

docker volume inspect "$VOLUME" > /dev/null 2>&1 || { echo "No volume $VOLUME: nothing to upgrade."; exit 0; }
if ! in_volume "test -s /var/lib/postgresql/$OLD_MAJOR/docker/PG_VERSION"; then
  echo "No PostgreSQL $OLD_MAJOR data in $VOLUME: nothing to upgrade."; exit 0
fi
if in_volume "test -s /var/lib/postgresql/$NEW_MAJOR/docker/PG_VERSION"; then
  echo "$VOLUME already holds PostgreSQL $NEW_MAJOR data: remove it or the $OLD_MAJOR data by hand."; exit 1
fi

log "Stopping the stack (nothing may write during the dump)"
docker compose stop

log "Dumping '$DB' with $OLD_IMAGE"
mkdir -p backups
DUMP="backups/${DB}-pg${OLD_MAJOR}-$(date +%Y%m%d-%H%M%S).dump"
docker rm -f "$TMP" > /dev/null 2>&1 || true
docker run -d --name "$TMP" -v "$VOLUME:/var/lib/postgresql" -e POSTGRES_PASSWORD=unused "$OLD_IMAGE" > /dev/null
trap 'docker rm -f "$TMP" > /dev/null 2>&1 || true' EXIT
until docker exec "$TMP" pg_isready -U "$USER_NAME" -d "$DB" -h 127.0.0.1 > /dev/null 2>&1; do sleep 1; done
docker exec "$TMP" pg_dump -U "$USER_NAME" -d "$DB" --format=custom > "$DUMP"
# The image's stop signal is SIGINT: a fast, clean shutdown
docker stop -t 60 "$TMP" > /dev/null
docker rm "$TMP" > /dev/null

log "Checking the dump"
docker run --rm -i "$OLD_IMAGE" pg_restore --list < "$DUMP" > /dev/null
echo "$DUMP ($(du -h "$DUMP" | cut -f1))"

log "Removing the PostgreSQL $OLD_MAJOR data directory (the dump is the backup)"
in_volume "rm -rf /var/lib/postgresql/$OLD_MAJOR"

log "Starting PostgreSQL $NEW_MAJOR and restoring"
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore -U "$USER_NAME" -d "$DB" --no-owner --exit-on-error < "$DUMP"

log "Starting the stack"
docker compose up -d --wait
echo "Done. Delete $DUMP once you are happy with the result."
