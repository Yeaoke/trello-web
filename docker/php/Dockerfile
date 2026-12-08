FROM composer:2 AS composer-bin
FROM php:8.5-fpm

RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip libfcgi-bin \
    && docker-php-ext-install pdo_pgsql \
    && pecl install apcu-5.1.28 && docker-php-ext-enable apcu \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY app/composer.json app/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist
COPY app/ ./
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-sortix.ini
RUN mkdir -p /var/lib/sortix/sessions && chown www-data:www-data /var/lib/sortix/sessions

CMD ["sh", "-ec", "install -d -o www-data -g www-data -m 0700 /var/lib/sortix/sessions; php bin/migrate up; exec php-fpm -F"]
