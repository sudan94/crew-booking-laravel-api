#!/bin/sh
# Runs before the container's command (web server or queue worker).
set -e

if [ -z "$APP_KEY" ]; then
    # Fine for a local demo: Sanctum tokens are hashed with SHA-256, not APP_KEY.
    # Deployed environments must set a real, fixed APP_KEY.
    APP_KEY="$(php artisan key:generate --show)"
    export APP_KEY
    echo "APP_KEY was empty: generated a temporary one for this container."
fi

# Caches are built here, not in the Dockerfile, because they bake in the
# environment variables, which only exist at runtime.
php artisan config:cache
php artisan route:cache
php artisan event:cache

if [ "$RUN_MIGRATIONS" = "true" ]; then
    php artisan migrate --force
    php artisan app:seed-demo
fi

exec "$@"
