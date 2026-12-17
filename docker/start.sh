#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-80}"
if [[ ! "${PORT}" =~ ^[0-9]+$ ]] || (( PORT < 1 || PORT > 65535 )); then
    PORT="80"
fi

sed -i -E "s/^Listen [0-9]+/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

if ! grep -q "^ServerName " /etc/apache2/apache2.conf; then
    echo "ServerName localhost" >> /etc/apache2/apache2.conf
fi

mkdir -p /var/www/html/database /var/www/html/uploads/studies
chown -R www-data:www-data /var/www/html/database /var/www/html/uploads

exec apache2-foreground