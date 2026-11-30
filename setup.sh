#!/usr/bin/env bash
# Usage: ./setup.sh my-shop-api
# Creates a fresh Laravel app and lays this overlay on top of it.
set -euo pipefail
APP="${1:-shop-api}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

command -v composer >/dev/null || { echo "composer is required"; exit 1; }
composer create-project laravel/laravel "$APP"
cd "$APP"

# Sanctum (API tokens) + its migration. Must run BEFORE the overlay replaces routes/bootstrap files.
php artisan install:api --no-interaction

composer require ezyang/htmlpurifier
composer require --dev nunomaduro/larastan knuckleswtf/scribe

# lay the overlay on top (app code, migrations, routes, config, tests, docs...)
rsync -a --exclude 'setup.sh' --exclude '.env.shop.example' --exclude 'README.md' "$HERE"/ ./
cp "$HERE/README.md" ./SHOP-README.md
rm -f tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php

cat "$HERE/.env.shop.example" >> .env
php artisan key:generate --force

echo
echo "Done. Next:"
echo "  1) edit .env (database, OWNER_EMAIL/OWNER_PASSWORD, PAYSTACK_SECRET_KEY, GOOGLE_CLIENT_ID)"
echo "  2) php artisan migrate --seed"
echo "  3) php artisan test"
echo "  4) php artisan serve  (and: php artisan queue:work, php artisan schedule:work)"
