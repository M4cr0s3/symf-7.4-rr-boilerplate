# Конфигурация и секреты

Конфигурация читается через окружение. [.env.example](../.env.example) содержит обязательные ключи без значений — скопируйте его в `.env` и заполните. `.env` и `.env.test` исключены из Git; `.env`, `.env.local`, `.env.*.local` и production-секреты не попадают в Docker-контекст ([.gitignore](../.gitignore), [.dockerignore](../.dockerignore)).

## Как загружается окружение

- **dev/test:** `config/bootstrap.php` вызывает Symfony Dotenv и загружает `.env` (если файла нет — например, в CI или контейнере — используются переменные процесса), затем обычные переопределения (`APP_ENV`, `.env.local`, `.env.test`). Хост-приложение и PHPUnit используют этот путь. Для локального запуска скопируйте `.env.example` в `.env` и заполните активные переменные.
- **prod:** если `APP_ENV=prod` передан процессу, Dotenv **не запускается**. Все обязательные значения должны прийти из process environment, Docker Secrets или внешнего secret manager. В production-образе нет `.env`.
- **Docker Compose (dev):** `compose.override.yaml` передаёт приложению переменные через `environment` и `env_file: .env`, интерполируя значения из `.env` (или файла, указанного `--env-file`). Поэтому `.env` не попадает в Docker-образ. Для локального `.env.local`: `docker compose --env-file .env.local up -d`.
- **Docker Compose (prod):** `compose.prod.yaml` монтирует `APP_SECRET`, `DATABASE_URL`, `REDIS_URL`, `AMQP_URL` как Docker Secrets и задаёт `<VAR>_FILE=/run/secrets/<VAR>`. Entrypoint читает эти файлы в переменные процесса до старта дочерних процессов. Значения не попадают в образ и Git.

## Проверка при старте

`StartupConfigurationValidator` запускается для каждого процесса (`http`, `jobs`, `outbox`, `management`, `cli`) до выполнения работы. Ошибка содержит имя параметра и правило, но не значение секрета. Проверяются:

- `APP_ENV` ∈ `dev|test|prod`, валидный `APP_TIMEZONE`, допустимый `LOG_LEVEL`; в prod запрещён DEBUG;
- `APP_SECRET` обязателен; в prod — не dev-заглушка и не короче 32 символов;
- `DATABASE_URL` обязателен и использует `mysql`/`mysqli`;
- `REDIS_URL` обязателен и использует `redis`/`rediss`;
- `AMQP_URL` (`amqp`/`amqps`) обязателен для `jobs`, `outbox` и созданного ими management-процесса; HTTP-роль не требует RabbitMQ;
- доли sampling в диапазоне `[0,1]`, корректные числовые таймауты/лимиты;
- при `MATRIX_ENABLED=true` обязательны URL, room id и access token;
- `TRAP_ENABLED=true` запрещён в prod;
- TTL, размеры батчей, lease, backoff, memory limits и worker counts — положительные/допустимые.

## Основные переменные

| Группа | Переменные | Назначение |
|---|---|---|
| Приложение | `APP_ENV`, `APP_DEBUG`, `APP_SECRET`, `APP_SERVICE`, `APP_TIMEZONE`, `RELEASE_VERSION` | окружение, сервис, версия релиза в логах/трейсах |
| MySQL / Doctrine | `DATABASE_URL` | DSN MySQL 8.4, например `mysql://app:pass@mysql:3306/app?serverVersion=8.4.0&charset=utf8mb4` |
| Redis / Cache | `REDIS_URL`, `CACHE_NAMESPACE`, `CACHE_EXAMPLE_TTL`, `CACHE_ALERTS_TTL` | подключение, namespace, TTL логических pools |
| RabbitMQ | `AMQP_URL` | DSN с vhost; `%2f` означает vhost `/` |
| Логи | `LOG_LEVEL`, `LOG_SAMPLE_RATE`, `SLOW_SQL_MS`, `SLOW_REDIS_MS`, `SQL_LOGGING_ENABLED`, `REDIS_LOGGING_ENABLED` | уровень, sampling успешных HTTP-событий, пороги и подробная трассировка |
| HTTP безопасность | `TRUSTED_PROXIES`, `CORS_ALLOWED_ORIGINS`, `CORS_ALLOWED_METHODS`, `CORS_ALLOWED_HEADERS`, `CORS_MAX_AGE` | доверенные reverse proxy и независимый CORS |
| OpenTelemetry | `OTEL_EXPORTER_OTLP_ENDPOINT`, `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`, `OTEL_SERVICE_NAME`, `OTEL_TRACES_SAMPLER_RATIO`, `OTEL_TRACES_PROCESSOR` | OTLP endpoint (пусто = no-op), sampling, processor |
| Sentry | `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_TRACES_SAMPLE_RATE` | независимый сбор ошибок; пусто = выключено |
| Matrix | `MATRIX_ENABLED`, `MATRIX_HOMESERVER_URL`, `MATRIX_ROOM_ID`, `MATRIX_ACCESS_TOKEN`, `MATRIX_NOTIFY_LEVEL`, `MATRIX_RATE_LIMIT_SECONDS`, `MATRIX_DEDUP_WINDOW_SECONDS`, `MATRIX_ALERT_THRESHOLD`, `MATRIX_HTTP_TIMEOUT`, `MATRIX_DLQ_GROWTH_THRESHOLD` | критические уведомления, агрегация/rate limit/recovery |
| Trap | `TRAP_ENABLED`, `TRAP_HOST`, `TRAP_PORT` (+ `VAR_DUMPER_FORMAT=server`, `VAR_DUMPER_SERVER`) | локальная диагностика, только dev |
| Outbox | `OUTBOX_BATCH_SIZE`, `OUTBOX_POLL_INTERVAL_MS`, `OUTBOX_LEASE_SECONDS`, `OUTBOX_PUBLISH_TIMEOUT`, `OUTBOX_MAX_ATTEMPTS`, `OUTBOX_BACKOFF_BASE_MS`, `OUTBOX_BACKOFF_MAX_MS`, `OUTBOX_RECOVERY_BATCH_SIZE`, `OUTBOX_HEARTBEAT_FILE` | параметры standalone publisher; `OUTBOX_PUBLISH_TIMEOUT` — общий бюджет connect + channel setup + ожидания publish confirm/return (валидатор требует `OUTBOX_LEASE_SECONDS >= OUTBOX_PUBLISH_TIMEOUT`) |
| Worker/HTTP | `HTTP_WORKERS`, `HTTP_MAX_JOBS`, `HTTP_MAX_MEMORY_MB`, `HTTP_EXEC_TTL_SECONDS`, `JOBS_WORKERS`, `JOBS_DLQ_WORKERS`, `JOBS_MAX_JOBS`, `JOBS_MAX_MEMORY_MB`, `JOBS_EXEC_TTL_SECONDS` | лимиты RoadRunner и Docker |
| Готовность | `READINESS_REQUIRE_REDIS`, `APP_MAIN_ROLE` | учитывать ли Redis как обязательную зависимость; роль основного процесса для management |
| Метрики | `METRICS_ENABLED`, `METRICS_RPC_ADDRESS` | отправка application metrics в RoadRunner Metrics plugin |
| Тесты/CI | `TEST_INTEGRATION`, `SWAGGER_UI_ENABLED` | включают интеграционные тесты и Swagger UI (в prod UI выключен по умолчанию) |

### Направления и worker pools

Список очередей и их индивидуальные параметры находятся в [config/messaging.yaml](../config/messaging.yaml): `prefetch`, `max_attempts`, `retry_delays_seconds`, `jitter_ratio`, `job_timeout_seconds`, `idempotency_retention_days`. Чтобы добавить направление, добавьте запись в `queues` и зарегистрируйте handler для его message types. Число worker-процессов:

- `JOBS_WORKERS` — значение по умолчанию для рабочего пула каждого направления;
- `JOBS_WORKERS_APP_NOTIFICATIONS`, `JOBS_WORKERS_APP_INTEGRATIONS`, `JOBS_WORKERS_APP_PROCESSING`, `JOBS_WORKERS_APP_MAINTENANCE` (имя = `JOBS_WORKERS_` + имя очереди в верхнем регистре с `_`) — индивидуальное переопределение;
- `JOBS_DLQ_WORKERS` — worker-процессов архиватора DLQ;
- `APP_JOBS_QUEUES` — необязательный список направлений через запятую, которые потребляет данный процесс (по умолчанию все).

Названия и количество направлений не зашиты в код: их формирует `MessagingConfig`, а `bin/render-jobs-config.php` создаёт из них конфигурацию RoadRunner.

## Секреты

Никогда не коммитить: значения `APP_SECRET`, `DATABASE_URL`, `REDIS_URL`, `AMQP_URL`, `SENTRY_DSN`, `MATRIX_ACCESS_TOKEN`, пароли инфраструктуры, private keys.

- В Git коммитится только `.env.example` с именами переменных без значений. `.env` и `.env.test` исключены из Git и Docker-контекста; не используйте production-процесс с локальными `.env`-файлами.
- В production используйте Docker Secrets (пример в `compose.prod.yaml`) или внешний secret manager (Vault, AWS Secrets Manager и т.п.).
- Entrypoint поддерживает `APP_SECRET_FILE`, `DATABASE_URL_FILE`, `REDIS_URL_FILE`, `AMQP_URL_FILE`, `SENTRY_DSN_FILE`, `MATRIX_ACCESS_TOKEN_FILE`, `MATRIX_HOMESERVER_URL_FILE`, `MATRIX_ROOM_ID_FILE`.
- `RuntimeConfig::__debugInfo()` маскирует чувствительные поля; логи и сообщения валидации не выводят значения секретов.
