#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-80}"

sed -i "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

mkdir -p /var/www/html/database /var/www/html/uploads/studies
chown -R www-data:www-data /var/www/html/database /var/www/html/uploads

exec apache2-foreground