# syntax=docker/dockerfile:1
#
# Images of the app, built from the repository root (docker-compose.prod.yml):
#   app — Laravel on PHP-FPM (also runs the scheduler)
#   web — Caddy, plain http on :80, serving public/ and PHP from the app;
#         HTTPS is the job of the proxy in front of it.

# ---------- PHP dependencies ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . ./
RUN composer dump-autoload --optimize --no-dev --no-interaction \
 && rm -rf tests deploy node_modules .env .env.* public/hot public/build public/storage \
      storage/logs/* storage/framework/cache/data/* storage/framework/sessions/* storage/framework/views/*

# ---------- Frontend build ----------
FROM node:22-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . ./
COPY --from=vendor /app/vendor ./vendor
RUN rm -f .env .env.* && npm run build

# ---------- App: PHP-FPM ----------
FROM php:8.2-fpm-bookworm AS app
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev libicu-dev \
      default-mysql-client unzip \
 && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql gd zip intl bcmath opcache exif pcntl \
 && apt-get purge -y --auto-remove libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev libicu-dev \
 && apt-get install -y --no-install-recommends libfreetype6 libjpeg62-turbo libpng16-16 libwebp7 libzip4 libicu72 \
 && rm -rf /var/lib/apt/lists/*
COPY deploy/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY deploy/entrypoint.sh /usr/local/bin/app-entrypoint
WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=frontend --chown=www-data:www-data /app/public/build /var/www/html/public/build
RUN ln -s /var/www/html/storage/app/public /var/www/html/public/storage \
 && mkdir -p storage/app/public storage/backups storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache \
 && chmod +x /usr/local/bin/app-entrypoint
USER www-data
ENV XDG_CONFIG_HOME=/tmp
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]

# ---------- Web: Caddy ----------
FROM caddy:2-alpine AS web
COPY deploy/Caddyfile /etc/caddy/Caddyfile
COPY --from=vendor /app/public /var/www/html/public
COPY --from=frontend /app/public/build /var/www/html/public/build
RUN ln -s /var/www/html/storage/app/public /var/www/html/public/storage
