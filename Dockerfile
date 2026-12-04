# Single image for the application (Apache + PHP). Built by `docker compose build`.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader

FROM php:8.3-apache
RUN apt-get update \
    && apt-get install --yes --no-install-recommends libpq-dev libicu-dev curl \
    && docker-php-ext-install pdo_pgsql intl opcache \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}/!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's/^ServerTokens .*/ServerTokens Prod/' -e 's/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'upload_max_filesize = 6M\npost_max_size = 64M\nmemory_limit = 512M\nmax_execution_time = 120\nexpose_php = Off\n' > "$PHP_INI_DIR/conf.d/simplebudget-uploads.ini"
WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache
COPY docker/entrypoint.sh /usr/local/bin/simplebudget-entrypoint
ENTRYPOINT ["simplebudget-entrypoint"]
CMD ["apache2-foreground"]
