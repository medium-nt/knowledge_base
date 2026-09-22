# База знаний — универсальный RAG-ассистент

Веб-приложение на Laravel: загрузка документов (PDF/DOCX/TXT), разбиение на чанки, эмбеддинги и векторный поиск в Postgres (pgvector), чат с ответами ИИ (GigaChat по умолчанию). Деплой на собственный VPS, всё в Docker.

## Требования

На VPS достаточно:

- Docker
- Docker Compose v2 (плагин `docker compose`)

Всё остальное — PHP, Composer, Postgres с pgvector, nginx — живёт в контейнерах. Node/npm не используются (фронтенд статический, без сборки), npm-этапов в Docker нет.

## Прод-установка на VPS

```bash
git clone <репоurl> knowledge_base
cd knowledge_base

# 1. Конфиг
cp .env.example .env
# отредактируйте .env, минимум:
#   DB_PASSWORD       — пароль БД (обязателен, без него compose не стартует)
#   GIGACHAT_AUTH_KEY — ключ авторизации GigaChat
#   APP_URL           — http://<ip-или-домен>:<APP_PORT>
#   APP_PORT          — наружный порт (по умолчанию 8080)
#   SEED_USER_PASSWORD — пароль стартовых пользователей (задайте ДО сида;
#                        по умолчанию «password» — только для локальной разработки)

# 2. Ключ приложения
docker compose run --rm --no-deps app php artisan key:generate

# 3. Сборка и запуск всех сервисов
docker compose up -d --build

# 4. Миграции и сиды
docker compose run --rm --no-deps app php artisan migrate --seed

# 5. Символическая ссылка storage -> public (один раз при деплое)
docker compose run --rm --no-deps app php artisan storage:link
```

Открыть `http://<ip>:8080`.

### Первый вход

Весь контур закрыт логином. Сиды создают трёх стартовых пользователей
(пароль у всех один — из `SEED_USER_PASSWORD` на момент сида):

| Email              | Роль     | Доступ                                          |
|--------------------|----------|-------------------------------------------------|
| `admin@kb.local`   | admin    | всё: чат, триаж, документы, базы, ИИ-настройки  |
| `curator@kb.local` | curator  | чат, триаж, проверенные ответы, документы, базы |
| `user@kb.local`    | user     | только чат                                      |

Сменить пароли после установки: пересохраните `SEED_USER_PASSWORD` в `.env`
и перезапустите сиды (`php artisan db:seed --force`) на чистой базе, либо
создайте своих пользователей через tinker. Роли назначаются полем `role`
таблицы `users` (`admin` / `curator` / `user`).

> Примечание: если миграция падает с ошибкой про расширение `vector` — в этом деплое действий не нужно: расширение уже входит в образ `pgvector/pgvector:pg17` и включается автоматически.

## Обновление

```bash
git pull
./update.sh
```

Скрипт пересобирает образ, накатывает миграции, обновляет кэши конфига/маршрутов/видов и перезапускает воркеры очередей.

## Локальная разработка (Windows/Linux)

Локально нужны PHP 8.4+ и Composer; Postgres удобнее всего поднять в Docker.

```bash
# 1. Поднять только БД (pgvector)
docker compose up -d db

# 2. Чтобы подключаться к БД с хоста, раскомментируйте в docker-compose.yml
#    блок ports у сервиса db (см. комментарий там):
#      ports:
#        - "5432:5432"

# 3. В .env для локальной разработки укажите:
#    DB_HOST=127.0.0.1
#    DB_PORT=5432
#    DB_DATABASE=knowledge_base
#    DB_USERNAME=knowledge_base
#    DB_PASSWORD=<ваш пароль>

composer install
php artisan key:generate
php artisan migrate --seed

# 4. Приложение
php artisan serve

# 5. Воркер очередей — в отдельном терминале (обработка загруженных
#    документов идёт через очередь, без него чат «зависает»)
php artisan queue:work
```

## Загрузка документов (CLI)

До появления админки документы добавляются artisan-командами:

```bash
# Загрузить файлы в базу знаний (slug или id базы; форматы pdf/docx/md/txt/html).
# По умолчанию пайплайн уходит в очередь — нужен запущенный queue:work.
php artisan rag:ingest reglamenty-kompanii docs/reglament.pdf docs/prikaz.docx

# То же синхронно, в текущем процессе (без воркера — удобно для проверки):
php artisan rag:ingest reglamenty-kompanii docs/reglament.pdf --sync

# Статусы документов (id, статус queued/parsing/embedding/ready/failed, версия,
# число фрагментов, ошибка):
php artisan rag:documents [база?]

# Переиндексировать документ новой версией (после смены эмбеддингов):
php artisan rag:reindex <id-документа>

# Проверить ИИ-подключения реальными запросами:
php artisan rag:test-ai
```

Пайплайн: парсинг → чанкование (~1200 симв. с перекрытием, под лимит окна
GigaChat Embeddings) → эмбеддинги батчами → pgvector. Дубликат по содержимому
в той же базе отклоняется; замена файла и переиндексация идут новой версией,
документ выпадает из выдачи до готовности новой версии (смешанных источников
не бывает); удаление убирает фрагменты из поиска сразу.

## Переменные окружения

| Переменная | По умолчанию | Описание |
|---|---|---|
| `APP_URL` | `http://localhost:8000` | Публичный URL приложения |
| `APP_PORT` | `8080` | Наружный порт nginx в проде (`web`) |
| `DB_CONNECTION` | `pgsql` | Драйвер БД — Postgres |
| `DB_HOST` | `db` | `db` в Docker-сети, `127.0.0.1` при локальной разработке |
| `DB_PORT` | `5432` | Порт Postgres |
| `DB_DATABASE` | `knowledge_base` | Имя базы данных |
| `DB_USERNAME` | `knowledge_base` | Пользователь БД |
| `DB_PASSWORD` | — | Пароль БД; в проде обязателен (compose не стартует без него) |
| `GIGACHAT_AUTH_KEY` | — | Ключ авторизации GigaChat (ИИ-провайдер по умолчанию) |
| `GIGACHAT_VERIFY_SSL` | `true` | Проверка SSL-сертификатов при обращении к API ИИ |
| `GIGACHAT_CA_FILE` | — | Путь к своему CA-бандлу (если нужен) |
| `RAG_EMBEDDING_DIMENSION` | `1024` | Размерность эмбеддингов; должна совпадать с колонкой `vector` в БД |
| `QUEUE_CONNECTION` | `database` | Драйвер очередей; Redis не используется |

## Стек и структура

- Laravel 13 (PHP 8.4), php-fpm + nginx, Postgres 17 с расширением pgvector.
- Драйверный ИИ-слой: провайдеры в `app/AI`, контракты в `app/Contracts` — GigaChat по умолчанию, замена провайдера без правки бизнес-кода.
- Очереди на драйвере `database` (без Redis), воркер — отдельный контейнер `queue`.
- Загруженные документы лежат в `storage/app`; в проде этот путь вынесен в Docker-volume `storage-data` и переживает пересборку.
