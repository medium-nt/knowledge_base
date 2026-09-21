# --- Этап 1: зависимости Composer ---
FROM composer:2 AS composer

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install --no-dev --no-scripts --optimize-autoloader --ignore-platform-reqs --no-interaction

# --- Этап 2: runtime (php-fpm) ---
FROM php:8.4-fpm-alpine

# Расширения: Postgres, intl, zip (PDF/DOCX-парсеры), pcntl/bcmath, opcache
RUN apk add --no-cache icu-dev libzip-dev zip oniguruma-dev postgresql-dev \
    && docker-php-ext-install pdo_pgsql pgsql intl zip pcntl bcmath opcache

WORKDIR /var/www/html

# Vendor собираем отдельным этапом — не тянем Composer в рантайм-образ
COPY --from=composer /app/vendor ./vendor

COPY . .

# Права на запись только для служебных каталогов Laravel
RUN chown -R www-data:www-data storage bootstrap/cache

# php artisan storage:link при сборке НЕ выполняется — см. README (команда при деплое)
CMD ["php-fpm"]
