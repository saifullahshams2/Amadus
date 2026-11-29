#!/bin/sh
set -e

cd /var/www/html

# Ensure .env exists for fresh installations
if [ ! -f .env ]; then
    cp .env.example .env
fi

# Ensure Laravel storage directories exist (important when mounting empty volumes)
mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    database

# Generate APP_KEY if missing
if ! grep -qE '^APP_KEY=base64:' .env; then
    php artisan key:generate --force --no-interaction
fi

# Ensure writable permissions for PHP-FPM (www-data)
chown -R www-data:www-data storage bootstrap/cache database .env
chmod -R 775 storage bootstrap/cache database

# Start PHP-FPM in background and Nginx in foreground
php-fpm -D
exec nginx -g "daemon off;"
