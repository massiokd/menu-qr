# 0. Dépendances Composer (SDK Chargily Pay) résolues sous PHP 8.2 (même version que le runtime,
#    pour éviter de sélectionner des paquets exigeant PHP >= 8.3)
FROM php:8.2-cli AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install zip
WORKDIR /app
COPY composer.json composer.lock* ./
RUN if [ -f composer.lock ]; then \
        composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader; \
    else \
        composer update --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader; \
    fi

FROM php:8.2-apache

# 1. Installer les librairies système
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libonig-dev \
    && rm -rf /var/lib/apt/lists/*

# 2. Configurer et installer les extensions PHP
RUN docker-php-ext-configure gd --enable-gd --with-freetype --with-jpeg --with-webp
RUN docker-php-ext-install pdo_pgsql curl gd mbstring

# 3. Limites d'upload
RUN echo "upload_max_filesize = 20M\npost_max_size = 20M\nmemory_limit = 256M" > /usr/local/etc/php/conf.d/uploads.ini

# 4. Activer mod_rewrite + en-têtes de sécurité
RUN a2enmod rewrite headers deflate

# 4b. PHP en mode production (erreurs dans les logs, jamais affichées aux visiteurs) + OPcache (pages plus rapides)
RUN docker-php-ext-install opcache \
    && printf "display_errors = Off\nlog_errors = On\nexpose_php = Off\nsession.cookie_path=/\nsession.cookie_httponly=1\nsession.cookie_samesite=Lax\nsession.cookie_secure=1\nsession.use_only_cookies=1\nsession.serialize_handler=php\nsession.gc_maxlifetime=3600\n" > /usr/local/etc/php/conf.d/security.ini \
    && printf "opcache.enable=1\nopcache.memory_consumption=128\nopcache.max_accelerated_files=10000\nopcache.validate_timestamps=1\nopcache.revalidate_freq=60\n" > /usr/local/etc/php/conf.d/opcache.ini

# 4c. Config Apache : blocage de .git / Dockerfile / config, /uploads sans exécution PHP, limites de mémoire
COPY fennetech-security.conf /etc/apache2/conf-available/fennetech-security.conf
RUN a2enconf fennetech-security

# 5. Script de démarrage
COPY docker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

WORKDIR /var/www/html
COPY . /var/www/html/
COPY --from=vendor /app/vendor /var/www/html/vendor

EXPOSE 80
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]