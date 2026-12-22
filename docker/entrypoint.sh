#!/bin/sh
set -e
cd /var/www/html

php artisan config:cache
php artisan route:cache

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate:fresh --force
fi

if [ "${RUN_SEEDER:-false}" = "true" ]; then
  php artisan db:seed --class=RolesAndPermissionsSeeder --force
  php artisan db:seed --class=TransactionCategoriesSeeder --force
  php artisan db:seed --class=Barbados1004ASeeder --force
fi

exec "$@"