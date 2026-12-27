# NELSIS CLOUD API (Laravel 12, PHP 8.3). One image, three roles: php-fpm (default), horizon (queue workers), scheduler.
# Build from the repository root:  docker build -f deploy/docker/api.Dockerfile -t nelsis/api:<tag> .
FROM composer:2 AS vendor
WORKDIR /app
COPY apps/api/composer.json ./
# composer.lock is not in the repository yet (Packagist was unreachable when the project was built). CI must create and commit it;
# until then this layer resolves versions at build time and builds are not reproducible. See docs/deployment/production-checklist.md.
COPY apps/api/composer.lock* ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --optimize-autoloader --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-redis

FROM php:8.3-fpm-alpine AS runtime
RUN apk add --no-cache icu-libs libpq libzip tini fcgi \
 && apk add --no-cache --virtual .build $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev linux-headers \
 && docker-php-ext-install -j2 pdo_pgsql intl bcmath opcache pcntl zip \
 && pecl install redis && docker-php-ext-enable redis \
 && apk del .build && rm -rf /tmp/pear
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/zz-nelsis.ini
COPY deploy/docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-nelsis.conf
WORKDIR /var/www/api
COPY apps/api/ ./
COPY --from=vendor /app/vendor ./vendor
RUN rm -rf tests .env dump.rdb storage/logs/* \
 && mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache \
 && php artisan package:discover --ansi || true
USER www-data
ENTRYPOINT ["/sbin/tini", "--"]
# Roles are chosen by the command in docker-compose.prod.yml: php-fpm | php artisan horizon | php artisan schedule:work
CMD ["php-fpm", "-F"]
HEALTHCHECK --interval=15s --timeout=3s --retries=5 CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 || exit 1
