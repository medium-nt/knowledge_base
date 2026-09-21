#!/usr/bin/env bash
set -e

# Обновление прод-деплоя «Базы знаний».
# Порядок: git pull && ./update.sh

# 1. Подтянуть свежие образы (db/web); ошибки не фатальны — образы могут быть локальными
docker compose pull 2>/dev/null || true

# 2. Пересобрать образ приложения (внутри — vendor из composer.lock)
docker compose build app

# 3. Поднять сервисы приложения; db не трогаем без необходимости
docker compose up -d --no-deps app queue web

# 4. Режим обслуживания на время миграций (если уже включён — не падаем)
docker compose run --rm --no-deps app php artisan down || true

# 5. Зависимости composer — на случай изменений в composer.lock
docker compose run --rm --no-deps app composer install --no-dev --optimize-autoloader --no-interaction

# 6. Миграции БД (без интерактивных подтверждений)
docker compose run --rm --no-deps app php artisan migrate --force

# 7. Кэш конфига, маршрутов и представлений — все три команды внутри контейнера
docker compose run --rm --no-deps app sh -c "php artisan config:cache && php artisan route:cache && php artisan view:cache"

# 8. Перезапустить воркеры очередей, чтобы подхватили новый код
docker compose exec -T app php artisan queue:restart

# 9. Снять режим обслуживания (ошибку не считаем фатальной)
docker compose run --rm --no-deps app php artisan up || true
