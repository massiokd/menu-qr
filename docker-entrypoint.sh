#!/bin/bash
set -e

# Gestion des permissions pour les images (utile pour le VPS)
mkdir -p /var/www/html/uploads
chown -R www-data:www-data /var/www/html/uploads

# Gestion du port (marche pour Render ET pour Dokploy)
PORT="${PORT:-80}"
sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

exec "$@"