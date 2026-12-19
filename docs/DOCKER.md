# Docker, Compose и hardening

## Образ

[Dockerfile](../Dockerfile) — multi-stage:

| Stage | Содержимое |
|---|---|
| `php-base` | `php:8.4.27-cli-bookworm` по digest, `apt-get upgrade` Debian-пакетов, `curl`, непривилегированный пользователь `app` (uid/gid 10001) |
| `php-builder` | `$PHPIZE_DEPS`, `pdo_mysql`, `pcntl`, `sockets`, Composer 2.11.4 |
| `vendor-prod` / `app-prod` | `composer install --no-dev`, только production-код, `openapi`, `docker`; без тестов, docs, `.env` |
| `app-dev` / `dev` | dev-зависимости, тесты и конфигурация для локальной разработки/CI |
| `runtime-base` | PHP 8.4.27, расширения, RoadRunner 3.5.0, `procps`, entrypoint, non-root |
| `runtime-prod` / `production` | production-код; финальный stage — `production` |

`production`/`runtime-prod` не содержат компиляторов, PHPUnit, PHPStan, PHP-CS-Fixer, Buggregator Trap и локальных `.env`. Проверка выполняется скриптом [scripts/check-prod.sh](../scripts/check-prod.sh) и CI.

`composer install` в build-стадиях поддерживает необязательный BuildKit secret `composer_auth` с JSON для `COMPOSER_AUTH`. CI передаёт его из `github.token`, чтобы не упираться в лимит анонимных запросов GitHub API; локальные сборки могут его не передавать.

## Compose-файлы

| Файл | Назначение |
|---|---|
| [compose.yaml](../compose.yaml) | базовые сервисы, сети, volumes, health checks, лимиты и hardening; production-target по умолчанию |
| [compose.override.yaml](../compose.override.yaml) | локальная разработка: dev target, локальные порты/creds, Buggregator, OTLP/Trap/Sentry dev-настройки; подхватывается автоматически |
| [compose.test.yaml](../compose.test.yaml) | изолированные `mysql-test`, `redis-test`, `rabbit-test` (tmpfs, без постоянных данных) и `app-test`, запускающий миграции и PHPUnit |
| [compose.prod.yaml](../compose.prod.yaml) | production: target `production`, отсутствие dev-инструментов, Docker Secrets, отдельные prod volumes, публикация только HTTP |

### Локальный запуск

```bash
docker compose up -d --build
docker compose exec app-http php bin/console doctrine:migrations:migrate --no-interaction
```

Dev override публикует на loopback: HTTP `8080`, MySQL `3306`, Redis `6379`, RabbitMQ Management `15672`, Buggregator UI `8000`. Внутренние `:8081`, `:9464`, `:9465`, RabbitMQ Prometheus `15692` не публикуются на хост.

### Тесты

```bash
docker compose -f compose.yaml -f compose.test.yaml run --rm --build app-test
```

`app-test` выполняет миграции test-БД и `vendor/bin/phpunit`; тестовые сервисы используют tmpfs и отдельные имена. При падении/остановке контейнеров данные тестов исчезают.

### Production

Создайте (вне Git) `.env.prod`:

```dotenv
MYSQL_DATABASE=app
MYSQL_USER=app
MYSQL_PASSWORD=<strong>
MYSQL_ROOT_PASSWORD=<strong-root>
RABBITMQ_DEFAULT_USER=app
RABBITMQ_DEFAULT_PASS=<strong>
SECRETS_DIR=./secrets
HTTP_BIND=0.0.0.0
HTTP_PORT=8080
RELEASE_VERSION=<release>

# опционально:
# LOG_LEVEL=info
# LOG_SAMPLE_RATE=0.1
# OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example:4318
# SENTRY_DSN=...
# MATRIX_ENABLED=true и MATRIX_* ...
```

В `SECRETS_DIR` положите файлы без лишних переводов строк: `APP_SECRET` (≥32 случайных символов), `DATABASE_URL`, `REDIS_URL`, `AMQP_URL`. `DATABASE_URL` должен содержать тот же пароль MySQL, `AMQP_URL` — данные пользователя RabbitMQ; hostnames внутри сети: `mysql`, `redis`, `rabbitmq`.

```bash
docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod up -d --build
docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod \
  run --rm --no-deps app-http php bin/console doctrine:migrations:migrate --no-interaction
```

Production overlay монтирует секреты в `/run/secrets/*`; entrypoint экспортирует их в переменные до старта worker-процессов. Конфигурация приложения в production не читает `.env`.

## Безопасность контейнеров

- PHP-сервисы работают под `uid=10001(app)`; `privileged` не используется;
- `cap_drop: [ALL]`, `no-new-privileges:true`, `pids_limit`, `mem_limit`, `cpus`;
- `read_only: true` для app-контейнеров; writable только tmpfs `/tmp` и `/app/var` (symfony cache/log; реальные логи идут в stderr);
- инфраструктурным сервисам выданы только минимально необходимые capabilities (`CHOWN`, `SETUID`, `SETGID`, `DAC_OVERRIDE`/`FOWNER` там, где нужно official entrypoint);
- итог: приложение не содержит компиляторов; dev-инструменты есть только в dev/test target;
- Docker logging driver `json-file` с ограничением размера ротации (`max-size`, `max-file`); собственный файловый logging в контейнерах не создаётся;
- сети: `api` (app-http и Buggregator в dev) и `backend` (`internal: true`: приложения, MySQL, Redis, RabbitMQ, Buggregator); инфраструктура не имеет маршрута из `api` напрямую;
- volumes: `mysql_data`, `redis_data`, `rabbitmq_data` (dev); production — отдельные `prod_*` volumes;
- в production публикуется только HTTP app-http; Broker/БД/Redis/management/metrics остаются во внутренней сети.

## Масштабирование

HTTP и Jobs — разные Compose-сервисы, поэтому масштабируются независимо:

```bash
docker compose up -d --scale app-http=3 --scale app-jobs=4
```

`app-jobs` внутри одного процесса содержит отдельный named pool для каждого направления и для DLQ. Независимая ёмкость направлений задаётся переменными `JOBS_WORKERS_<SAFE_QUEUE_NAME>` (см. [CONFIGURATION.md](CONFIGURATION.md)); имена pool и pipeline создаются из конфигурации, а не из кода. Для выделения отдельного контейнера под направление задайте `APP_JOBS_QUEUES=app.notifications` (или несколько через запятую) и масштабируйте этот экземпляр/сервис; список очередей не влияет на HTTP и Outbox Publisher. Количество экземпляров не зашито в код.

`outbox-publisher` также можно запускать в нескольких экземплярах: захват записей конкурентно-безопасен, lease и fencing предотвращают двойное подтверждение одним владельцем.

## Health checks

Compose healthcheck app-контейнеров обращается к внутреннему readiness management listener (`127.0.0.1:8081/internal/health/ready`). Запуск основного RoadRunner и management сервиса координирует [docker/entrypoint.sh](../docker/entrypoint.sh): при завершении одного процесса второй получает SIGTERM, контейнер завершается и перезапускается (`restart: unless-stopped`). В `stop_grace_period` учтено время на in-flight операции и RoadRunner `endure.grace_period`.
