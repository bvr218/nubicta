#!/usr/bin/env bash
# Se ejecuta en el servidor despues de cada push a main.
set -e
export COMPOSER_ALLOW_SUPERUSER=1
cd /var/www/erp
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader -q
npm ci --silent
npm run build --silent
php artisan migrate --force
if [ -e public/storage ] && [ ! -L public/storage ]; then
    echo "public/storage existe y no es un enlace simbólico" >&2
    exit 1
fi
ln -sfn ../storage/app/public public/storage
php artisan optimize:clear -q
php artisan optimize -q
chown -R www-data:www-data storage bootstrap/cache
supervisorctl restart erp-horizon >/dev/null 2>&1 || true
systemctl reload php8.3-fpm
echo "DEPLOY_OK $(git rev-parse --short HEAD)"
