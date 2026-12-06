FROM webdevops/php-apache:8.2

# Tout est déjà pré-installé (GD, PDO_PGSQL, cURL, etc.) - ZERO compilation !

# Limites d'upload
RUN echo "upload_max_filesize = 20M\npost_max_size = 20M\nmemory_limit = 256M" > /opt/docker/etc/php/php.ini

# Activer mod_rewrite
RUN a2enmod rewrite

WORKDIR /var/www/html
COPY . /var/www/html/

# L'image webdevops expose déjà le port 80 et gère l'entrypoint (permissions, etc.)
EXPOSE 80