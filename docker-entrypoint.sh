#!/usr/bin/env bash
set -euo pipefail

# Allow Render dynamic $PORT binding (default 10000)
PORT="${PORT:-10000}"
sed -i "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i "s/:80>/:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Materialize optional Aiven / cloud MySQL SSL CA cert from env var (base64 or PEM)
if [ -n "${MYSQL_SSL_CA_B64:-}" ]; then
  echo "${MYSQL_SSL_CA_B64}" | base64 -d > /tmp/mysql-ca.pem
  export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA:-/tmp/mysql-ca.pem}"
elif [ -n "${MYSQL_SSL_CA_PEM:-}" ]; then
  printf '%b\n' "${MYSQL_SSL_CA_PEM}" > /tmp/mysql-ca.pem
  export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA:-/tmp/mysql-ca.pem}"
fi

mkdir -p storage/app/public/uploads storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data storage bootstrap/cache

php artisan storage:link || true

if [ -n "${APP_KEY:-}" ]; then
  php artisan migrate --force
  php artisan db:seed --force
  php artisan jagate:bootstrap-admin
  php artisan config:cache
  php artisan route:cache
  php artisan view:cache
fi

exec apache2-foreground
