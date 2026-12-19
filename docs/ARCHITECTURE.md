# Архитектура

## Компоненты

```text
                 публичный порт 8080 (только app-http)
                              │
                        ┌─────▼──────┐
   HTTP-клиент ────────►│ app-http   │──► MySQL 8.4 ◄──┐
                        │ RoadRunner │──► Redis (cache, │
                        │ + HttpKernel│    fail-open)    │
                        └─────┬──────┘                   │
                              │ HTTP-транзакция           │
                              ▼                           │
                 examples + outbox_messages (одна БД-транзакция)
                                                          │
┌──────────────────────────────┐    claim/lease (SKIP LOCKED)│
│ outbox-publisher (отдельный) │◄─────────────────────────┘
│ короткая txn → publish →    │──► RabbitMQ app.events ──► durable work queues
│ confirm + mandatory/return  │                              │
└──────────────────────────────┘                              ▼
                                               ┌──────────────────────────┐
                                               │ app-jobs                 │
                                               │ RoadRunner Jobs consumer │
                                               │ work pools + DLQ pools   │
                                               └───────┬─────────┬────────┘
                                                       │         │
                                          business + processed_messages в одной
                                          MySQL-транзакции; ACK только после COMMIT
                                                       │         │
                              ошибка → retry TTL lane → DLX   окончательно → DLQ
                                                                          │
                                                                          ▼
                                                                  MySQL DLQ registry
                                                                  (архив + Console)
```

### HTTP Application

`app-http` — RoadRunner HTTP listener → PSR-7 → Symfony `HttpKernel` → контроллеры. PHP-FPM, Nginx и Apache не используются. Основной обработчик — [public/http.php](../public/http.php), общий слой приложения — `src/Http/*`. Валидация входных данных выполняется Symfony Validator, преобразование — Serializer; ошибки централизованно превращаются в единый JSON-контракт.

В том же контейнере работает отдельный management RoadRunner с [public/management.php](../public/management.php) на `:8081`. Он обслуживает `/internal/health/*`. Разделение ролей проверяется в [RouteScopeSubscriber](../src/Http/EventSubscriber/RouteScopeSubscriber.php): публичный worker не маршрутизирует internal-пути, даже если порт ошибочно опубликован. Management worker не отправляет метрики в основной процесс.

### Background Jobs

`app-jobs` — отдельный контейнер и отдельный RoadRunner. Он не обслуживает HTTP-трафик. Каждое направление из [config/messaging.yaml](../config/messaging.yaml) имеет собственный именованный worker pool и pipeline; DLQ-архиватор имеет отдельный pool. Task приходит через AMQP-драйвер RoadRunner Jobs, обрабатывается [JobWorker](../src/Infrastructure/Messaging/JobWorker.php). Symfony Messenger отсутствует.

Порядок обработки:

1. Извлечь конверт и W3C trace context, открыть операционный контекст.
2. В одной MySQL-транзакции выполнить бизнес-изменения и вставить `processed_messages(message_id, handler)`. Уникальность `(message_id, handler)` защищает от повторного выполнения.
3. После `COMMIT` выполнить `ack()`.
4. При временной/неизвестной ошибке в пределах лимита — опубликовать в TTL-retry-очередь с подтверждением и только затем ACK исходной доставки.
5. При постоянной ошибке или исчерпании попыток — опубликовать в DLQ направления и ACK. DLQ-архиватор сохраняет сообщение в MySQL-реестр и ACK-ает терминальную доставку.

### Outbox Publisher

`outbox-publisher` — самостоятельный процесс `php bin/console app:outbox:work`, не являющийся Jobs consumer. Он захватывает пачку записей короткой транзакцией с `SELECT … FOR UPDATE SKIP LOCKED`, фиксирует транзакцию, затем публикует сообщения вне транзакции MySQL. Подтверждение публикации — publisher confirm + `mandatory` и проверка returned messages. После успеха статус обновляется условно по владельцу lease. Подробно: [OUTBOX.md](OUTBOX.md).

## Слои исходного кода

| Каталог | Ответственность |
|---|---|
| `src/Domain` | Контракт обработчика, `MessageEnvelope`, доменные исключения. Не зависит от Symfony/Infrastructure. |
| `src/Application` | Минимальные сценарии использования (`ExampleService`) и DTO. |
| `src/Infrastructure` | DBAL/ORM, Outbox, RabbitMQ, Redis, логирование, observability, health, runtime-контекст. |
| `src/Http` | Контроллеры, запросы, ответы, event subscribers HTTP-уровня. |
| `src/Console` | CLI-команды приложения и DLQ. |
| `config` | Symfony Config, маршруты, сервисы, messaging-настройки направлений. |
| `migrations` | Версионируемая схема MySQL. |
| `docker`, Compose | Сборка, запуск и hardening. |
| `openapi` | Контракт OpenAPI 3.1. |

Слои намеренно умеренные: нет CQRS, Event Sourcing, тяжёлых DDD-абстракций и лишних интерфейсов. Интерфейсы введены там, где есть реальная граница: `MessageHandlerInterface`, инфраструктурные адаптеры.

## Долгоживущие workers и очистка состояния

PHP-процессы RoadRunner не завершаются после запроса/задачи. [OperationRuntime](../src/Infrastructure/Runtime/OperationRuntime.php) задаёт границу операции:

- создаёт `OperationContext` (request/correlation/message/job id), кладёт его в `OperationContextHolder`, поднимает корневой span и scope Sentry;
- если инициализация Sentry/span бросает исключение, `begin()` сам снимает Sentry scope и очищает holder, чтобы следующий запрос воркера не получил `LogicException('An operation is already active...')`;
- в `finally` завершает span и отсоединяет OTel scope, снимает Sentry scope, очищает Monolog-контекст через holder;
- очищает Doctrine EntityManager, откатывает незавершённую транзакцию и сбрасывает manager; DBAL-соединение **не закрывается** и переиспользуется следующей операцией воркера (без нового TCP+auth handshake к MySQL);
- любые сервисы с состоянием операции получают его только из текущего контекста или создают локально; request/identity объекты не хранятся в singleton-сервисах.

Symfony Security Bundle отсутствует, поэтому identity/security context нет по построению. Тест [WorkerIsolationTest](../tests/Functional/WorkerIsolationTest.php) проверяет два последовательных запроса в одном kernel/контейнере; [TracingTest](../tests/Unit/Infrastructure/Observability/TracingTest.php) — вложенные spans и detach; [JobWorkerTest](../tests/Integration/JobWorkerTest.php) — идемпотентность и очистку после Jobs.

## Надёжность и семантика доставки

- RabbitMQ: AMQP 0.9.1, classic queues, durable exchange/queues, persistent messages, `publisher confirms`, `mandatory` + return listener.
- Jobs: at-least-once. Ручной ACK после коммита; падение до ACK приводит к redelivery. Exactly-once на транспорте не обещается; идемпотентность — в MySQL.
- Retry: ограниченные попытки, exponential backoff с jitter, отдельные TTL-полосы и DLX; бесконечный `NACK requeue=true` не используется.
- Outbox: lease, fencing по `locked_by`, восстановление просроченных lease, повторы, статус `failed`. Возможная дубликатная публикация после падения между publish и commit статуса — штатная, покрывается идемпотентностью consumer.
- DLQ: отдельная очередь на направление; реестр в MySQL обеспечивает поиск, аудит, replay с исходным `message_id` через Outbox.

## Наблюдаемость

Monolog пишет JSON Lines в `stderr`; RoadRunner worker-канал настроен в `raw`, чтобы не оборачивать JSON в logfmt, а собственные логи RoadRunner имеют `encoding: json`. Метрики приложения отправляются в RoadRunner Metrics plugin по RPC и доступны на внутреннем `/metrics`; RabbitMQ публикует собственные метрики через `rabbitmq_prometheus`. OpenTelemetry SDK создаёт spans и передаёт W3C Trace Context в HTTP-заголовках и AMQP `rr_headers`. Sentry получает исключения независимо от Monolog и обогащается `trace_id`/`span_id` из активного OTel span. Matrix используется только для критических агрегированных уведомлений.
