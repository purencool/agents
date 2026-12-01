#!/bin/sh
set -e

# Cache config AFTER env vars are available
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec "$@"
