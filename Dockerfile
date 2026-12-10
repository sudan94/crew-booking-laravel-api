# One image for the web app, the queue worker and the migrations.
# FrankenPHP = the Caddy web server with PHP built in: one process, no php-fpm.
# PHP 8.2 to match local and CI: the same seeder gives 60,793 bookings on 8.3 vs 60,973 on 8.2,
# and the docs (EXPLAIN outputs) refer to the 8.2 data set.
FROM dunglas/frankenphp:1-php8.2 AS base

RUN install-php-extensions pdo_mysql bcmath intl opcache pcntl zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first, so this layer is cached until composer.lock changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/app/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/app/entrypoint.sh /usr/local/bin/app-entrypoint
COPY docker/app/predeploy.sh /usr/local/bin/app-predeploy
RUN chmod +x /usr/local/bin/app-entrypoint /usr/local/bin/app-predeploy

# Plain HTTP on 8080. TLS is handled in front of us (Railway's edge, or nobody locally).
ENV SERVER_NAME=":8080" \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

EXPOSE 8080

ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
