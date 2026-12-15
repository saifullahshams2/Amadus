#!/bin/sh
set -e

cd /var/www/html

umask 077
mkdir -p storage/installer
if [ ! -f .env ]; then
    if [ ! -f storage/installer/.env ]; then
        if [ -f storage/installed ]; then
            echo "Restore the previous container's .env to storage/installer/.env before upgrading." >&2
            exit 1
        fi
        cp .env.example storage/installer/.env
        # The container serves on port 9090, not the local development port 8000.
        sed -i 's|^APP_URL=.*|APP_URL=http://localhost:9090|' storage/installer/.env
    fi
    ln -sf storage/installer/.env .env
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
if [ -z "${APP_KEY:-}" ] && ! grep -qE '^APP_KEY=.+' .env; then
    php artisan key:generate --force --no-interaction
fi

# Ensure writable permissions for PHP-FPM (www-data)
chown -R www-data:www-data storage bootstrap/cache database .env
chmod 700 storage/installer
chmod 600 .env
# Nginx and PHP-FPM run under different users.
umask 022

# Start PHP-FPM in background and Nginx in foreground
php-fpm -D
exec nginx -g "daemon off;"
