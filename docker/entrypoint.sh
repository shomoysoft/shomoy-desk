#!/bin/sh
set -e

if [ -n "$DB_HOST" ]; then
    echo "Waiting for database at $DB_HOST:${DB_PORT:-3306}..."
    until php -r "new PDO('mysql:host=$DB_HOST;port=${DB_PORT:-3306}', '$DB_USERNAME', '$DB_PASSWORD');" 2>/dev/null; do
        sleep 1
    done
    echo "Database is up."
fi

# Documents live on the storage volume; make sure the folders exist on a fresh volume.
mkdir -p storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan filament:optimize

# Deliberately NOT running migrate:fresh here, ever — that would wipe all
# clients, projects and payments. Set RUN_MIGRATIONS=true to apply pending
# migrations (non-destructive) on boot.
if [ "$RUN_MIGRATIONS" = "true" ]; then
    php artisan migrate --force
fi

exec "$@"
