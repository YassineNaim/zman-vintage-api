#!/bin/sh
# Wasmer Edge startup: ensure public/storage exists, run migrations, serve Laravel.
php artisan storage:link >/dev/null 2>&1 || true
php artisan migrate --force
exec php -S 0.0.0.0:8080 -t public
