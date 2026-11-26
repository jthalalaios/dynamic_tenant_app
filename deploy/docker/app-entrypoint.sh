#!/bin/sh
# Production entrypoint (every role). Unlike the development entrypoint it never migrates,
# seeds or starts background processes: in Kubernetes each of those is its own container
# (app:deploy init container, queue / scheduler / reverb Deployments), so replicas scale
# independently and a crash restarts exactly the process that failed.
set -eu
cd /var/www/html

# storage/ and bootstrap/cache/ are empty volumes in the pod: recreate the layout Laravel expects
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/framework/testing storage/logs bootstrap/cache

# Config / routes / events / views cached from *this* container's environment, so a changed
# ConfigMap or Secret applies on the next rollout without rebuilding the image
php artisan optimize --no-interaction > /dev/null

exec "$@"
