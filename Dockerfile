# syntax=docker/dockerfile:1

# ---- PHP dependencies: production packages only, optimized autoloader --------
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json ./
# Resolve for the runtime PHP, not the one bundled with the composer image.
RUN composer config platform.php 8.4.0 \
    && composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress --ignore-platform-req=ext-bcmath

COPY . .
RUN composer dump-autoload --no-dev --no-scripts --optimize --classmap-authoritative

# ---- Front-end: Tailwind scans the Blade views and Livewire classes -----------
FROM node:26-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
COPY app/Livewire ./app/Livewire
RUN npm run build

# ---- Runtime: Apache + mod_php, one image for web, queue and scheduler --------
FROM php:8.4-apache-bookworm

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pcntl opcache bcmath \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/entrypoint.sh /usr/local/bin/entrypoint

WORKDIR /var/www/html

COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

RUN mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views storage/app/private bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x /usr/local/bin/entrypoint

HEALTHCHECK --interval=10s --timeout=3s --start-period=20s --retries=5 \
    CMD test "${CONTAINER_ROLE:-app}" != "app" || curl -fsS http://localhost/up > /dev/null || exit 1

ENTRYPOINT ["entrypoint"]
CMD ["apache2-foreground"]
