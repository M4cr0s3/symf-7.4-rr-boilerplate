# Технический PoC: результаты и зафиксированные решения

PoC выполнялся в Docker-контейнерах до основной реализации. Ниже — проверенные версии и находки, повлиявшие на архитектуру.

## Зафиксированная матрица версий

| Компонент | Версия / фиксация |
|---|---|
| PHP CLI | `8.4.27` (`php:8.4.27-cli-bookworm`, digest `sha256:b3e907a1…47200fe`) |
| Symfony | `7.4 LTS`, `framework-bundle`/`http-kernel`/`http-foundation` и др. — `7.4.27` (часть компонентов `7.4.25`–`7.4.26`), ограничение серии `^7.4` |
| Composer | `2.11.4` (builder image + lock v2) |
| RoadRunner | `3.5.0`, digest образа `sha256:74404eae…c648e` |
| RoadRunner HTTP PHP | `spiral/roadrunner-http` `4.2.3` |
| RoadRunner Jobs PHP | `spiral/roadrunner-jobs` `4.10.0` |
| RoadRunner Workers / API DTO | `roadrunner/worker` `3.8.2`, `roadrunner/api-dto` `2.6.0` |
| RoadRunner Metrics PHP | `spiral/roadrunner-metrics` `3.4.1` |
| AMQP publisher | `php-amqplib/php-amqplib` `3.8.0` |
| Doctrine ORM / DBAL | `3.8.0` / `4.6.0` |
| Doctrine Migrations / bundle | `3.10.0` / `doctrine-bundle` `2.19.4`, `doctrine-migrations-bundle` `3.7.1` |
| Predis / Symfony Cache | `3.8.2` / `symfony/cache` `7.4.27` |
| Monolog | `3.14.0`, `symfony/monolog-bundle` `4.1.0` |
| OpenTelemetry PHP | `open-telemetry/sdk` `1.20.0`, `api` `1.14.0`, `exporter-otlp` `1.8.0` |
| Sentry PHP | `sentry/sentry` `4.40.0` |
| Buggregator Trap (dev) | `buggregator/trap` `1.29.1`; сервер `ghcr.io/buggregator/server:2.21.0` |
| MySQL | `8.4.13` (LTS, InnoDB) |
| Redis | `8.2.13` |
| RabbitMQ | `4.2.9` (`management` + `rabbitmq_prometheus`) |
| PHPUnit / PHPStan / PHP-CS-Fixer | `11.5.58` / `2.4.0` / `3.95.33` |
| JSON Schema validator (dev) | `opis/json-schema` `2.6.3` |

Точные версии PHP-пакетов зафиксированы в [composer.lock](../composer.lock); Docker-образы и инструменты — в [Dockerfile](../Dockerfile), Compose-файлах и [composer.json](../composer.json).

## Проверки раздела 24 ТЗ

| # | Проверка | Результат |
|---|---|---|
| 1 | RoadRunner 3.x + PHP 8.4.27 | Пройдено. Бинарник `3.5.0`, PHP `8.4.27`; HTTP и Jobs работают в контейнере. |
| 2 | Symfony 7.4 через RoadRunner HTTP | Пройдено. PSR-7 → `HttpFoundationFactory` → `HttpKernel` → `PsrHttpFactory`; проверены POST/GET, ошибки, CORS, docs, health. |
| 3 | Jobs SDK + AMQP 0.9.1 driver | Пройдено на `roadrunner-jobs 4.10.0` + RR `3.5.0`: реальная публикация в RabbitMQ, `waitTask()`, ack, worker pools. |
| 4 | ACK/NACK/requeue | Проверено: ручной `ack()` после коммита; временная ошибка → подтверждённая публикация в retry-очередь → ACK; падение до ACK → redelivery; бесконечный NACK не используется. Подробности в [JobWorkerTest](../tests/Integration/JobWorkerTest.php). |
| 5 | Publisher confirms + unroutable | Штатный producer RoadRunner не предоставляет mandatory/return. Реализован адаптер `ReliablePublisher` на `php-amqplib`: `confirm_select`, `mandatory=true`, `set_return_listener`, `wait_for_pending_acks_returns`. Тесты подтверждают возврат unroutable и ошибку. |
| 6 | Delayed retry topology | Пройдено: фиксированные TTL-очереди + DLX возвращают сообщение в work queue после задержки; тест ждёт фактического возврата. Jitter — выбор одной из трёх TTL-полос, без per-message TTL и head-of-line blocking. |
| 7 | DBAL + `SKIP LOCKED` | Пройдено на MySQL 8.4: fork-тест двух независимых publisher-соединений, 24 записи, каждая захвачена ровно один раз. |
| 8 | OpenTelemetry для RoadRunner/Symfony | Реализован ручной SDK-инструментарий для HTTP, Jobs, RabbitMQ, DBAL, Redis, HTTP client; W3C контекст проверен в интеграционном тесте публикации. OTLP/HTTP exporter проверен локально: Buggregator `/api/traces` получил spans. Внешний Collector не разворачивается по ТЗ. |
| 9 | Sentry + OpenTelemetry | Sentry SDK независим от Monolog; события получают `trace_id`/`span_id` активного OTel span и operation context. Автотесты Sentry/OTel-контекста — без реального внешнего DSN; живой smoke опционален. |
| 10 | Безопасный вывод Monolog | `php://stderr` + `logs.channels.worker.mode: raw` у RoadRunner. Проверено: строки PHP-воркеров попадают в Docker logs как чистый JSON Lines без префикса RR. |
| 11 | Метрики RoadRunner + application metrics | Проверено: `:9464/metrics` содержит `rr_http_*`, `app_http_*`, `rr_jobs_*`, `app_jobs_*`; `:8081/metrics` Outbox Publisher отдаёт DB-derived gauge-метрики; RabbitMQ Prometheus доступен на `:15692`. |
| 12 | Graceful shutdown и падение процессов | RR supervisor/endure настроены; Docker stop_grace_period; Outbox обрабатывает SIGTERM; после остановки очередь/сообщения восстанавливаются at-least-once. Проверки описаны в [TESTING.md](TESTING.md), live-проверка остановки RabbitMQ подтвердила независимость liveness HTTP. |

## Важные находки, повлиявшие на реализацию

1. **Конфликт runtime-адаптера и Jobs SDK.** `runtime/roadrunner-symfony-nyholm 1.0.0` требует старый `roadrunner-php/roadrunner-api-dto` (`^1.6`), а `spiral/roadrunner-jobs 4.10.0` — новый `roadrunner/api-dto ^2.1`; пакеты не могут сосуществовать. Использован совместимый собственный bootstrap на `spiral/roadrunner-http 4.2.3` + `symfony/psr-http-message-bridge` + `HttpKernel` (ТЗ допускает Symfony Runtime **или совместимый bootstrap**).
2. **Symfony 7.4.27.** Зафиксирован патч-уровень с исправлением декабрьской уязвимости PSR-7/RoadRunner-интеграции (CVE-2026-149647); версия `framework-bundle`/затронутых компонентов — не ниже `7.4.27` там, где доступно.
3. **Формат AMQP-заголовков RoadRunner.** При прямой публикации `rr_headers` должен быть AMQP-полем типа byte array (`x`), а не longstr. Иначе Jobs plugin не разбирает пользовательские заголовки, включая `pool`, и multi-pool consumer отклоняет задачу. Это учтено в `AmqpWireCodec`; тесты покрывают маршрутизацию worker pool.
4. **Точки в именах pipeline.** Конфигурационный загрузчик RoadRunner воспринимает точки в ключах pipeline как вложенность. Конфигурационные id pipeline сделаны без точек (`queue_app_processing`), при этом AMQP queue name и логическое имя в сообщении остаются `app.processing`.
5. **Метрики и health не должны смешиваться.** Management listener работает в том же контейнере, но не отправляет метрики в основной процесс: health-запросы не попадают в HTTP request-метрики приложения. Проверено на живом контейнере.
6. **Redis TTL и идемпотентность.** Ключи кеша используют безопасный для PSR-6 разделитель `-` (двоеточие запрещено Symfony Cache).
7. **Doctrine logging.** Встроенный DBAL logging отключён; используется собственный middleware, который не собирает и не логирует SQL-параметры.
8. **Логи RoadRunner.** Канал `worker` переведён в `raw`, иначе RoadRunner оборачивал JSON PHP-логов в собственный logfmt; собственные логи RR используют `encoding: json`.

## Что проверено автотестами, а что требует внешних учётных данных

- Полный набор автотестов выполнен в изолированном Compose-окружении с реальными MySQL 8.4.13, Redis 8.2.13 и RabbitMQ 4.2.9.
- Production target собран и проверен: PHP 8.4.27, RoadRunner 3.5.0, non-root `uid=10001`, отсутствуют PHPUnit/PHPStan/Buggregator Trap и `.env`.
- Production Compose с Docker Secrets развёрнут отдельным проектом: миграция, POST → Outbox → RabbitMQ → Job → `processed`, Docs=404, internal endpoints недоступны с хоста.
- **Sentry и Matrix:** реальные внешние DSN/URL/токены не предоставлялись. Логика покрыта unit-тестами (включая ошибки доставки Matrix, агрегацию, подавление повторов и recovery); Sentry SDK инициализируется только при заданном DSN, ошибки не ломают операцию. Локальный Sentry-smoke через Buggregator выполнен: событие типа `sentry` принято `/api/events`. Matrix проверен MockHttpClient; живой внешний smoke — опционально, с тестовыми учётными данными через окружение.
- **OTLP-экспорт во внешний Collector:** внешний Collector не входит в первоначальную поставку. Без endpoint приложение работает с no-op provider; с endpoint — OTLP/HTTP protobuf exporter. Локально в dev endpoint указывает на Buggregator (`http://buggregator:8000`), и получение spans подтверждено `/api/traces` (включая HTTP/Jobs/DB/... spans).
- **Docker image security scan:** настроен CI job с Trivy и Composer audit; локально зависимости проверены `composer audit` (уязвимостей не найдено). Для production-внедрения рекомендуется повторить сканирование в вашем registry pipeline.
