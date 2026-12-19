# Тестирование и качество кода

## Запуск

```bash
# Изолированный test-стек: mysql-test, redis-test, rabbit-test на tmpfs;
# app-test выполняет миграции и все наборы PHPUnit
docker compose -f compose.yaml -f compose.test.yaml run --rm --build app-test

# Статический анализ и стиль (dev-образ)
docker compose run --rm --no-deps app-http composer analyse
docker compose run --rm --no-deps app-http composer cs:check

# Только unit-тесты без инфраструктуры (в контейнере уже собранного dev-образа)
docker compose -f compose.yaml -f compose.test.yaml run --rm --no-deps app-test vendor/bin/phpunit --testsuite Unit
```

Интеграционные и функциональные тесты требуют `TEST_INTEGRATION=1` (задаётся в `compose.test.yaml`); без него они явно помечаются skipped, чтобы случайный запуск на хосте не трогал чужие БД.

Фактический финальный прогон встроенного dev-образа в изолированном test Compose: **47 tests, 443 assertions, OK**; PHPStan level 6 — `[OK] No errors`; PHP-CS-Fixer — 0 files to fix; `composer validate --strict` — valid; `composer audit` — уязвимостей не найдено.

## Уровни и состав

| Набор | Что проверяет |
|---|---|
| `tests/Unit` | `MessageEnvelope` (валидный/невалидный JSON, версии, UUID, headers); `MessagingConfig` (defaults/overrides, jitter-полосы); классификатор ошибок; redaction секретов; JSON-формат логов; OTel spans/detach; Monolog context только в активной операции; `OperationRuntime` (сбой инициализации span не оставляет holder/OTel scope занятыми); CriticalAlertNotifier (Matrix агрегация/rate limit/recovery/ошибки); ObservedHttpClient (traceparent, отсутствие секретов в логах, transport failure) |
| `tests/Integration` | реальные MySQL, Redis, RabbitMQ: атомарность OutboxWriter/rollback; claim/lease/fencing/recovery/backoff; fork-конкуренция двух publisher-ов; идемпотентность JobExecutor и откат бизнес-изменений; DLQ archive idempotency, replay с тем же message_id, audit; JobWorker success/duplicate, manual ACK после commit, temporary retry с реальным TTL/DLX-возвратом, permanent/unknown → DLQ; ReliablePublisher mandatory return, confirms, traceparent, persistent properties |
| `tests/Functional` | Symfony WebTestCase: создание/получение Example, единый JSON-контракт, request/correlation headers, коды 400/415/422/404/405, CORS preflight/deny/allow, блокировка internal routes на HTTP-scope, Swagger/OpenAPI в non-prod; явный cache-aside и инвалидация после Job; изоляция двух последовательных HTTP-запросов в одном kernel/контейнере (holder, OTel scope, ORM identity map, открытое и переиспользуемое без reconnect DB-соединение) |
| `tests/Contract` | все API-маршруты документированы и наоборот; реальные ответы 201/200/400/415/422/404/405 валидируются JSON Schema 2020-12 (OpenAPI 3.1); примеры спецификации валидны по своим схемам; закоммиченный снимок совпадает с генерацией NelmioApiDocBundle (`OpenApiDocumentationSyncTest`) |

Набор также документирует обязательные сценарии ТЗ:

- повторная доставка RabbitMQ и идемпотентность — `JobWorkerTest`, `JobExecutorTest`;
- Outbox recovery после сбоев и конкурентная обработка — `OutboxRepositoryTest`;
- DLQ и replay — `DlqFlowTest`, live-проверка команд;
- graceful shutdown/worker restart — конфигурация RR/entrypoint + live-проверка остановки RabbitMQ; рекомендуется дополнительно выполнять chaos-проверки в staging (kill -9 worker, остановка брокера/БД во время операций);
- недоступность MySQL/Redis/RabbitMQ — live-проверки readiness/liveness и fail-open кеша; в PHPUnit проверяются логика зависимостей/ошибок, а не обязательно каждый сетевой сбой.

## Live-проверки, выполненные при разработке

1. `docker compose up -d --build` → все app- и infra-контейнеры healthy; миграции применяются; цепочка POST `/api/v1/examples` → `outbox_messages` → RabbitMQ → `app-jobs` → `examples.status=processed` работает.
2. Внутренние `/metrics` HTTP/Jobs содержат `rr_http_*`, `app_http_*` (health-запросы не засоряют); Outbox `/metrics` содержит `app_outbox_*`; RabbitMQ `:15692/metrics` содержит `rabbitmq_queue_*` с per-queue labels.
3. Логи PHP-воркеров приходят в Docker logs как чистые JSON Lines; логи RR — тоже JSON.
4. Остановлен RabbitMQ: `app-jobs` liveness=200, readiness=503; `app-http` readiness=200 и публичный GET продолжает работать. После запуска RabbitMQ готовность восстанавливается.
5. Недоступность Redis (остановлен контейнер): публичный GET/создание работают (fail-open cache), readiness HTTP не зависит от Redis при `READINESS_REQUIRE_REDIS=false`; ошибки кеша логируются. Включайте `READINESS_REQUIRE_REDIS=true`, если приложение реально требует Redis.
6. DLQ: сообщение с неизвестным типом дошло до `app.processing.dlq`, архивировано в MySQL; `app:queue:dlq:stats/list/show/retry` проверены; после retry сообщение снова попало в DLQ с тем же `message_id`, `dead_letter_count=2`, появилась аудит-запись.
7. Production target: PHP 8.4.27, RR 3.5.0, uid 10001, отсутствуют PHPUnit/PHPStan/Trap/tests/.env; production Compose с Docker Secrets отдельным project name развёрнут, миграция и цепочка POST→Job→processed работают; `/docs` и `/internal/health/ready` с хоста недоступны (404).
8. Trap: `app:debug:trap` в dev вернул успешную отправку, событие `var-dump` появилось в Buggregator `/api/events`; в production-образе Trap отсутствует.
9. Sentry (локальный эмулятор): `scripts/smoke-sentry.php` с dev DSN Buggregator отправил событие; `/api/events` вернул событие типа `sentry`. Внешний Sentry с реальным DSN не проверялся.
10. OpenTelemetry (локальный эмулятор): после HTTP-запросов Buggregator `/api/traces` содержал полученные OTLP-трейсы (`sources: ["otel"]`); экспортёр OTLP/HTTP protobuf работает, endpoint `http://buggregator:8000` (Buggregator добавляет `/v1/traces`).

## Статические проверки и CI

- PHPStan level 6, paths `src`; конфигурация [phpstan.neon](../phpstan.neon). Проверено: `[OK] No errors`.
- PHP-CS-Fixer, правила `@Symfony`, `@PHP84Migration`, `declare_strict_types`, упорядочивание импортов; конфигурация [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php). После форматирования PHPStan и тесты повторно прогнаны.
- Composer: `composer validate --strict`, `composer audit`; lock-файл и dev-зависимости зафиксированы.
- CI workflow [.github/workflows/ci.yml](../.github/workflows/ci.yml): quality + integration tests с сервисами MySQL/Redis/Rabbit, production image build, проверка отсутствия dev-классов, Trivy scan (HIGH/CRITICAL, ignore-unfixed, exit-code 1).

## Что не покрыто автоматизированным live-тестом

- реальные внешние Sentry и Matrix (нет тестовых учётных данных; логика покрыта unit-тестами и опциональным живым smoke по окружению);
- реальный OTLP collector (по ТЗ не разворачивается; exporter и propagation покрыты кодом/интеграционным тестом, без endpoint — no-op);
- полноценный chaos-тест `kill -9` каждого процесса в CI (часть сценариев проверяется тестами состояний и live-проверками; для production рекомендуется регулярный chaos в staging).
