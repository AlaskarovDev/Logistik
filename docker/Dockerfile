# Production image: PHP-FPM + nginx (serversideup), app code baked in.
FROM composer:2.8 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

FROM serversideup/php:8.3-fpm-nginx

USER root
RUN install-php-extensions intl bcmath gd exif pdo_pgsql redis
# MSSQL driver for the Logo connector (installs Microsoft ODBC Driver 18).
RUN ACCEPT_EULA=Y install-php-extensions sqlsrv pdo_sqlsrv
ENV PHP_OPCACHE_ENABLE=1 \
    PHP_MEMORY_LIMIT=512M \
    PHP_UPLOAD_MAX_FILE_SIZE=25M \
    PHP_POST_MAX_SIZE=30M \
    PHP_MAX_EXECUTION_TIME=120 \
    NGINX_WEBROOT=/var/www/html/public \
    SSL_MODE=off

COPY --chown=www-data:www-data --from=vendor /app /var/www/html
RUN rm -rf /var/www/html/tests /var/www/html/docker/dev \
    && mkdir -p /var/www/html/storage/framework/{cache,sessions,views} /var/www/html/storage/logs /var/www/html/storage/app/private \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

USER www-data
WORKDIR /var/www/html
RUN php artisan package:discover --ansi \
    && php artisan filament:assets \
    && rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php
