# Stage 1: Build Vite frontend assets (only copies frontend files so PHP edits stay cached)
FROM node:22-alpine AS assets
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.* ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# Stage 2: PHP 8.4 + Apache production runtime with fast precompiled extensions
FROM php:8.4-apache

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    curl \
    git \
    unzip \
    && install-php-extensions \
        bcmath \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_mysql \
        zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist

COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

RUN printf '#!/usr/bin/env bash\n\
set -e\n\
PORT_NUM="${PORT:-8080}"\n\
sed -i "s/80/${PORT_NUM}/g" /etc/apache2/ports.conf /etc/apache2/sites-available/000-default.conf\n\
php artisan config:cache\n\
php artisan route:cache || true\n\
php artisan view:cache\n\
php artisan migrate --force\n\
exec apache2-foreground\n' > /usr/local/bin/start-container \
    && chmod +x /usr/local/bin/start-container

EXPOSE 8080
CMD ["/usr/local/bin/start-container"]
