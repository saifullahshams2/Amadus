# Stage 1: Build frontend assets
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY resources resources
COPY vite.config.js ./
RUN npm run build

# Stage 2: Install production PHP dependencies
FROM php:8.5-cli-alpine AS vendor
WORKDIR /app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader

# Stage 3: Lightweight PHP 8.5 + Nginx runtime
FROM php:8.5-fpm-alpine

ENV APP_ENV=production \
    APP_DEBUG=false

RUN apk add --no-cache \
        nginx \
        sqlite-libs \
        libxml2 \
        oniguruma \
        libzip \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        sqlite-dev \
        libxml2-dev \
        oniguruma-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_sqlite \
        pdo_mysql \
        mbstring \
        xml \
        bcmath \
        zip \
    && apk del .build-deps \
    && rm -rf /var/cache/apk/* /tmp/*

WORKDIR /var/www/html

# Copy application source, vendor, and built assets
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build

# Run Laravel package discovery with production vendor
RUN php artisan package:discover --ansi --no-interaction && test ! -e .env

# Nginx & entrypoint setup
COPY docker/nginx.conf /etc/nginx/http.d/default.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /run/nginx

EXPOSE 9090

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
