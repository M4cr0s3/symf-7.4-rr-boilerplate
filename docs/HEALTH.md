# Health Checks и graceful shutdown

## Endpoints

Внутренний management HTTP listener работает в каждом app-контейнере на `0.0.0.0:8081` и **не публикуется на хост**. Он обслуживает:

| Endpoint | Назначение |
|---|---|
| `GET /internal/health/live` | liveness процесса/воркера |
| `GET /internal/health/ready` | readiness к выполнению своей работы |
| `GET /internal/health/dependencies` | детальная доступность MySQL, Redis, RabbitMQ (только внутренний контур) |
| `GET /metrics` | только для контейнера Outbox Publisher (DB-derived метрики); для HTTP/Jobs заблокирован |

Ответы health — JSON `{status, checks}`; 200 при `ok`, 503 при `unavailable`. `checks` содержит имя, ok, latency_ms и безопасный класс ошибки (без DSN/сообщений). Снаружи/public API эти сведения не раскрываются: [RouteScopeSubscriber](../src/Http/EventSubscriber/RouteScopeSubscriber.php) возвращает 404 на `/internal/*` и `/metrics` для HTTP-роли; management-роль не маршрутизирует публичные/иные пути. Порт не публикуется Compose.

## Liveness

- **HTTP:** RoadRunner status plugin (`127.0.0.1:9465/health?plugin=http`) — есть активные HTTP-workers; внешние зависимости не проверяются.
- **Jobs:** RoadRunner status для `jobs` — worker pool жив; liveness не зависит от RabbitMQ/MySQL.
- **Outbox:** свежесть heartbeat-файла (`/tmp/outbox-heartbeat`), который обновляет цикл publisher. Порог — `max(5s, 5*poll_interval+2s)`; зависший процесс становится не live.
- **Management:** собственный ответ процесса.

Проверка при недоступном RabbitMQ: `app-jobs` liveness остаётся 200, readiness — 503, `app-http` readiness — 200. Это подтверждено live-проверкой; публичный HTTP при этом продолжает работать.

## Readiness

Readiness включает liveness-проверку и только фактические зависимости роли:

- **HTTP:** MySQL (`SELECT 1`); Redis не обязателен по умолчанию, потому что кеш fail-open; RabbitMQ не проверяется. При `READINESS_REQUIRE_REDIS=true` Redis добавляется (для приложений, где он реально обязателен).
- **Jobs:** MySQL + RabbitMQ (без них consumer не может надёжно обрабатывать/подтверждать); Redis — только если `READINESS_REQUIRE_REDIS=true`.
- **Outbox:** liveness heartbeat + MySQL + RabbitMQ; Redis не требуется.

Проверки имеют короткие таймауты (SQL/Redis/AMQP connect 1.5–3 сек), выполняются Docker healthcheck раз в 30 сек с timeout 5s, start_period 25s — без избыточной нагрузки. `DependencyHealthChecker` при ошибке MySQL закрывает соединение, чтобы следующий вызов переподключился.

`/internal/health/dependencies` всегда проверяет MySQL, Redis, RabbitMQ и возвращает 503, если любая из них недоступна — это диагностический, а не readiness endpoint.

## Docker healthcheck

Compose использует `curl -fsS http://127.0.0.1:8081/internal/health/ready`. MySQL — `mysqladmin ping`; Redis — `redis-cli ping`; RabbitMQ — `rabbitmq-diagnostics -q ping`. Healthcheck не публикует внутренние сведения во внешнюю сеть.

## Graceful shutdown

- Основной RoadRunner и management RoadRunner запускаются entrypoint-скриптом; Docker `stop_grace_period` (HTTP 45s, Jobs 90s, Outbox 30s) больше `endure.grace_period` (HTTP 35s, Jobs 75s, manager 10s).
- При SIGTERM RoadRunner прекращает приём новых HTTP-запросов и выдачу новых Jobs, даёт текущим worker-операциям завершиться в пределах grace, затем завершает workers. Текущая Job завершает транзакцию и ACK; не успевшая — останется unacked и будет доставлена снова.
- Outbox ловит SIGTERM/SIGINT через `pcntl_async_signals`, завершает текущий батч/операцию, закрывает AMQP-соединение и OTel provider; незавершённые lease будут восстановлены после истечения.
- При штатной остановке worker/outbox вызываются `forceFlush`/`shutdown` OpenTelemetry. Sentry flush вызывается после capture; scope снимается `OperationRuntime`.
- Если один из двух процессов в контейнере (main/management) завершается аварийно, entrypoint останавливает второй и возвращает ненулевой код; Docker restart policy перезапускает контейнер.

## RoadRunner lifecycle

- HTTP pool: `HTTP_WORKERS`, `HTTP_MAX_JOBS`, `memory_limit` supervisor = `HTTP_MAX_MEMORY_MB`, `exec_ttl=HTTP_EXEC_TTL_SECONDS`, `ttl/idle_ttl=3600s`, `allocate_timeout`, `destroy_timeout`, `max_queue_size`.
- Jobs pools: для каждого направления и DLQ задаются `num_workers`, `JOBS_MAX_JOBS`, `memory_limit` supervisor = `JOBS_MAX_MEMORY_MB`, `exec_ttl` = `job_timeout_seconds` направления (DLQ — 30s).
- Перезапуск worker после лимитов выполняет RoadRunner supervisor; жизненный цикл процесса/контейнера — Docker restart policy.

