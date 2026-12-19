# Symfony API Skeleton

Минимальный, но готовый к эксплуатации API Skeleton на **PHP 8.4.27**, **Symfony 7.4 LTS** и **RoadRunner 3.5.0**. HTTP и фоновые задачи работают в разных RoadRunner-процессах; надёжная доставка построена на MySQL InnoDB, RabbitMQ (AMQP 0.9.1), Transactional Outbox, ручных ACK и идемпотентных Jobs.

Подробности: [архитектура](docs/ARCHITECTURE.md), [результаты PoC](docs/POC.md), [эксплуатация](docs/OPERATIONS.md), [соответствие ТЗ](docs/ACCEPTANCE.md).

## Быстрый старт

Требуются Docker Engine с Compose v2 и свободные локальные порты `8080`, `3306`, `6379`, `15672`, `8000` (инфраструктурные порты публикуются только на `127.0.0.1`).

```bash
# 0. Создать .env из шаблона и заполнить обязательные переменные
cp .env.example .env
# откройте .env и заполните все активные переменные

# 1. Собрать dev-образы и запустить приложение и инфраструктуру
docker compose up -d --build

# 2. Применить миграции (один раз при первом запуске)
docker compose exec app-http php bin/console doctrine:migrations:migrate --no-interaction

# 3. Создать пример: HTTP-запрос, Outbox и фоновая Job в одном сценарии
curl -i -X POST http://127.0.0.1:8080/api/v1/examples \
  -H "Content-Type: application/json" \
  -d '{"name":"First example"}'

# 4. Посмотреть структурированные логи всех PHP-процессов
docker compose logs -f app-http app-jobs outbox-publisher

# 5. Проверить результат через GET по id из ответа
curl http://127.0.0.1:8080/api/v1/examples/<id>
```

После обработки Job поле `status` изменится с `pending` на `processed`. Swagger UI доступен в development: <http://127.0.0.1:8080/docs> (NelmioApiDocBundle, ассеты встроены из vendor — без CDN), сгенерированная спецификация — [openapi/openapi.yaml](openapi/openapi.yaml).

Локальный Buggregator UI: <http://127.0.0.1:8000>. RabbitMQ Management UI: <http://127.0.0.1:15672> (логин/пароль — `RABBITMQ_DEFAULT_USER` / `RABBITMQ_DEFAULT_PASS` из вашего `.env`).

### Полезные команды

```bash
# Остановить проект
docker compose down

# Остановить и удалить локальные volumes (данные, очередь, Redis)
docker compose down -v

# Полный набор тестов в изолированном test-окружении
docker compose -f compose.yaml -f compose.test.yaml run --rm --build app-test

# Только статические проверки (в уже собранном dev-образе)
docker compose run --rm --no-deps app-http composer analyse
docker compose run --rm --no-deps app-http composer cs:check

# Примеры DLQ-команд
docker compose exec app-http php bin/console app:queue:dlq:stats
docker compose exec app-http php bin/console app:queue:dlq:list app.processing
docker compose exec app-http php bin/console app:queue:dlq:show <message_id>
docker compose exec app-http php bin/console app:queue:dlq:retry <message_id> --actor operator
docker compose exec app-http php bin/console app:queue:dlq:purge <message_id> --actor operator
```

Опасные операции DLQ в интерактивном режиме запрашивают подтверждение; в неинтерактивном режиме требуется явный `--force`. `retry-all` принимает `--limit` от 1 до 100.

## Сервисы

| Сервис Compose | Назначение | Публикация портов |
|---|---|---|
| `app-http` | RoadRunner HTTP + Symfony HttpKernel и внутренний management listener | `127.0.0.1:8080` (только локальный HTTP) |
| `app-jobs` | RoadRunner Jobs: пулы по направлениям и архиватор DLQ | нет |
| `outbox-publisher` | Отдельный долгоживущий издатель Transactional Outbox | нет |
| `mysql` | MySQL 8.4 LTS, постоянный volume | `127.0.0.1:3306` только в dev overlay |
| `redis` | Redis 8.2, постоянный volume | `127.0.0.1:6379` только в dev overlay |
| `rabbitmq` | RabbitMQ 4.2.9 + management + Prometheus plugin | `127.0.0.1:15672` только в dev overlay |
| `buggregator` | локальный Trap/Buggregator | `127.0.0.1:8000` только в dev overlay |

В каждом контейнере приложения рядом с основным процессом работает отдельный management RoadRunner listener на `:8081` (health и, для Outbox Publisher, `/metrics`). Он не опубликован на хост. Основной `/metrics` HTTP/Jobs доступен на `:9464`, status plugin RoadRunner — на `:9465`; все три порта доступны только внутри Docker-сети.

## Конфигурация

Шаблон окружения — [.env.example](.env.example): скопируйте его в `.env` и заполните обязательные переменные. `.env` и `.env.test` исключены из Git, реальные секреты в Git не хранятся:

- локально можно переопределить значения в `.env.local` (Symfony) или запустить Compose с `--env-file .env.local`;
- production-образ **не содержит** `.env` и не читает его: значения приходят из окружения/секретов;
- в production Compose секреты `APP_SECRET`, `DATABASE_URL`, `REDIS_URL`, `AMQP_URL` монтируются как Docker Secrets, entrypoint читает `*_FILE` в переменные процесса;
- обязательные настройки проверяются при старте каждого процесса, сообщения не содержат значений секретов.

Полный справочник переменных, ролей и секретов: [docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Production Compose

Production-конфигурация использует тот же образ, но собирает target `production`: без dev-зависимостей, исходников тестов, компиляторов и `.env`. В ней нет Buggregator и публикации инфраструктурных портов.

```bash
# Создайте .env.prod (не коммитить) с MYSQL_*, RABBITMQ_* и SECRETS_DIR.
# В каталоге секретов создайте APP_SECRET, DATABASE_URL, REDIS_URL, AMQP_URL.
docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod up -d --build
docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod \
  run --rm --no-deps app-http php bin/console doctrine:migrations:migrate --no-interaction
```

Подробно: [docs/DOCKER.md](docs/DOCKER.md). Пример локальной проверки production-образа и стека — в [docs/POC.md](docs/POC.md).

## Документация

- [Архитектура и потоки данных](docs/ARCHITECTURE.md)
- [PoC: проверенные версии, находки и ограничения](docs/POC.md)
- [Конфигурация и секреты](docs/CONFIGURATION.md)
- [Docker Compose, hardening и масштабирование](docs/DOCKER.md)
- [HTTP API и OpenAPI](docs/API.md)
- [Jobs и идемпотентность](docs/JOBS.md)
- [Очереди RabbitMQ и retry-топология](docs/QUEUES.md)
- [Transactional Outbox](docs/OUTBOX.md)
- [DLQ и Console-команды](docs/DLQ.md)
- [Логирование](docs/LOGGING.md)
- [Метрики](docs/METRICS.md)
- [OpenTelemetry](docs/OPENTELEMETRY.md)
- [Health Checks и graceful shutdown](docs/HEALTH.md)
- [Sentry, Matrix и Buggregator Trap](docs/SENTRY_MATRIX_TRAP.md)
- [Тестирование и качество кода](docs/TESTING.md)
- [Эксплуатационный runbook](docs/OPERATIONS.md)
- [Матрица приёмки по 28 критериям](docs/ACCEPTANCE.md)

## Границы первоначальной версии

В проект намеренно не входят reverse proxy, Kubernetes, Prometheus/Grafana/Loki/Tempo/Jaeger, Symfony Security Bundle, JWT/OAuth2, пользователи, сессии, роли, Symfony Messenger, CQRS и Event Sourcing. API stateless; заголовки вида `X-User-Id` не создают identity. CORS — независимая настройка. Точки расширения для будущего reverse proxy, OTLP-коллектора, Sentry, Matrix и Prometheus уже предусмотрены конфигурацией.

## Лицензия

Учебный/внутренний skeleton; см. `license` в [composer.json](composer.json).
