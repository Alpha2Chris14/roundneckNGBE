#!/usr/bin/env bash
set -e
cd /app

# The volume is mounted over /app/storage and hides anything baked into the image,
# so recreate the folder structure on every start. This creates missing folders only
# and never touches existing files.
mkdir -p storage/app/public storage/app/private \
         storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs

# public/storage lives in the image, not the volume, so relink on every start
php artisan storage:link --force

# Cache at runtime so Railway's real variables are used
php artisan config:cache
php artisan route:cache
php artisan event:cache

exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"