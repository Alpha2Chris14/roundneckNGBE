#!/usr/bin/env bash
set -e
cd /app

# The volume hides anything baked into /app/storage, so rebuild the folder structure.
# This only creates missing folders and never touches existing files.
mkdir -p storage/app/public storage/app/private \
         storage/framework/{cache/data,sessions,views} storage/logs

php artisan storage:link --force
php artisan config:cache
php artisan route:cache
php artisan event:cache

exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"