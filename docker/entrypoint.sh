#!/bin/sh
# One image, three roles (CONTAINER_ROLE): the web app, the queue worker (budget
# alerts, invitations, bank syncs) and the scheduler (recurring entries). Only the
# web container migrates, so the others never race it; compose starts them once the
# app is healthy.
set -e

role="${CONTAINER_ROLE:-app}"

# Artisan runs as www-data so caches and compiled views stay writable by Apache.
artisan() {
    su -s /bin/sh www-data -c "php artisan $*"
}

# Config and routes are cached at start, not at build: they depend on runtime env.
artisan optimize --no-interaction

case "$role" in
    app)
        artisan migrate --force --no-interaction

        if [ "${DEMO_SEED:-false}" = "true" ]; then
            # Idempotent: safe on every start.
            artisan db:seed --force --no-interaction
        fi

        exec "$@"
        ;;
    queue)
        exec su -s /bin/sh www-data -c "exec php artisan queue:work --tries=3 --backoff=10 --max-time=3600"
        ;;
    scheduler)
        exec su -s /bin/sh www-data -c "exec php artisan schedule:work"
        ;;
    *)
        echo "Unknown CONTAINER_ROLE: $role (expected app, queue or scheduler)" >&2
        exit 1
        ;;
esac
