#!/bin/sh
set -e

# Ensure Laravel storage and cache directories exist
mkdir -p /var/www/html/storage/framework/cache/data \
         /var/www/html/storage/framework/sessions \
         /var/www/html/storage/framework/views \
         /var/www/html/storage/logs \
         /var/www/html/bootstrap/cache

# Fix permissions for storage and bootstrap/cache
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true

# Ensure public storage symlink exists (relative so it works across app & nginx containers)
if [ ! -L /var/www/html/public/storage ] && [ ! -e /var/www/html/public/storage ]; then
    ln -s ../storage/app/public /var/www/html/public/storage 2>/dev/null || true
fi

exec "$@"
