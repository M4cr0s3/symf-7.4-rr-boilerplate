# Jobs и идемпотентность

HTTP и Jobs работают в разных контейнерах и разных RoadRunner-процессах. HTTP не запускает consumer и не использует RabbitMQ для синхронной обработки. Для публикации из HTTP-транзакции используется Outbox. Symfony Messenger не установлен.

## Конфигурация

Направления и параметры задаются в [config/messaging.yaml](../config/messaging.yaml):

```yaml
defaults:
  prefetch: 10
  max_attempts: 5
  retry_delays_seconds: [5, 30, 120]
  jitter_ratio: 0.2
  job_timeout_seconds: 60
  idempotency_retention_days: 90
queues:
  app.processing:
    prefetch: 10
    max_attempts: 5
    retry_delays_seconds: [10, 60, 300]
    jitter_ratio: 0.2
```

Из этого файла команда [render-jobs-config.php](../bin/render-jobs-config.php) генерирует конфигурацию RoadRunner при старте `app-jobs`:

- каждый work pipeline получает собственный named worker pool (`work_app_processing`) и собственный pool архиватора DLQ (`dlq_app_processing`);
- `prefetch`, `pools.*.num_workers`, `supervisor.exec_ttl` и `max_worker_memory`/`max_jobs` применяются к соответствующему пулу;
- AMQP queues, exchange и bindings объявляются идемпотентно [RabbitTopology](../src/Infrastructure/Messaging/RabbitTopology.php) и затем RR pipelines.

Параметры worker-процессов: [CONFIGURATION.md](CONFIGURATION.md#направления-и-worker-pools).

## Формат сообщения

```json
{
  "message_id": "019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35",
  "message_type": "skeleton.example.requested",
  "schema_version": 1,
  "correlation_id": "019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a36",
  "created_at": "2026-12-19T12:00:00+00:00",
  "payload": {"example_id": "019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34"},
  "headers": {
    "attempt": "1",
    "traceparent": "00-…-…-01",
    "message_id": "…",
    "correlation_id": "…",
    "pool": "work_app_processing"
  }
}
```

`MessageEnvelope::fromJson()` проверяет UUID, schema_version=1, timestamp, payload и строковые headers. Невалидный конверт/JSON — постоянная ошибка (не retry): исходные байты архивируются в DLQ для разбора оператором.

AMQP-представление для RoadRunner Jobs: body = конверт; properties: persistent (`delivery_mode=2`), `content_type=application/json`, `message_id`, `correlation_id`, `type`; application headers: `rr_id`, `rr_job`, `rr_pipeline`, `rr_headers` (byte array с JSON map<string,string[]>), `rr_delay=0`, `rr_priority`, `rr_auto_ack=false`. `rr_pipeline` в wire-заголовке — логическое имя очереди (например `app.processing`); конфигурационный идентификатор RR pipeline без точек (`queue_app_processing`), поскольку RR трактует точки в ключах как вложенность.

## Обработчик

Handler реализует [MessageHandlerInterface](../src/Domain/Contract/MessageHandlerInterface.php):

- `supports(string $messageType): bool`;
- `handle(MessageEnvelope $envelope): void`.

Сообщение о неизвестном типе — постоянная ошибка → DLQ. Пример: [ExampleRequestedHandler](../src/Infrastructure/Messaging/Handler/ExampleRequestedHandler.php) — помечает Example обработанным и инвалидирует кэш. Он выполняется **внутри** транзакции, открытой `JobExecutor`; handler не вызывает `commit` сам. Для временной/постоянной ошибки бросаются `TemporaryException`/`PermanentException`; прочие исключения классифицируются как unknown и имеют ограниченное число попыток.

## Идемпотентность

[JobExecutor](../src/Infrastructure/Messaging/JobExecutor.php):

1. Находит handler по `message_type`; отсутствие — permanent.
2. Проверяет наличие `processed_messages(message_id, handler)`; если есть — возвращает duplicate-success без вызова handler.
3. Открывает MySQL-транзакцию, вызывает handler, вставляет `processed_messages`, делает commit.
4. Любое исключение откатывает и бизнес-изменения, и отметку. Гонка двух доставок разрешается уникальным индексом `(message_id, handler)`: проигравший откатывается; если запись уже закоммичена — считается duplicate-success.

`handler` — FQCN класса обработчика. Срок хранения записей должен покрывать максимальное окно retry и ручного replay (в конфиге есть `idempotency_retention_days`; для production добавьте периодическую очистку только записей старше этого срока). Для внешних API handler должен использовать idempotency key, если API его поддерживает: откат MySQL не отменяет внешний вызов.

## ACK/NACK и ошибки

Решение и `ack()/nack()/requeue()` находятся в [JobWorker](../src/Infrastructure/Messaging/JobWorker.php):

- **Успех/дубликат:** ACK после commit бизнес-транзакции и `processed_messages`.
- **Временная ошибка (Transient):** если `attempt < max_attempts`, сообщение публикуется с подтверждением в соответствующую retry-очередь с `attempt+1`, затем ACK исходной доставки. Если `attempt >= max_attempts` — DLQ, затем ACK.
- **Постоянная ошибка (Permanent / невалидное сообщение):** DLQ, затем ACK.
- **Неизвестная ошибка (Unknown):** как временная, но с ограничением попыток; после исчерпания — DLQ.
- **Сбой инфраструктуры при публикации retry/DLQ или ACK:** воркер не подтверждает исходную доставку; исключение завершает PHP worker, RabbitMQ возвращает unacked в очередь после закрытия канала, RoadRunner перезапускает worker. Бесконечный `NACK requeue=true` не используется.

Повторная доставка при падении worker до ACK — штатная. Гарантия at-least-once, не exactly-once. `auto_ack=false`, `requeue_on_fail=false`.

## Retry-политика

- Exponential backoff: для очереди задаётся экспоненциально растущая последовательность задержек `retry_delays_seconds` (общие defaults + переопределение для очереди); номер попытки выбирает соответствующую ступень, последняя ступень используется для дальнейших попыток до `max_attempts`.
- Jitter: для каждой базовой задержки создаются TTL-полосы `[base*(1-jitter), base, base*(1+jitter)]` (минимум 1 сек); publisher случайно выбирает полосу. Это ограниченный jitter без per-message TTL и head-of-line blocking.
- Для `app.processing` по умолчанию: 10/60/300 сек, jitter 0.2, до 5 попыток доставки (первая + 4 retry). Для `app.integrations`: до 6 попыток и 5/30/120/600 сек. Значения переопределяются для каждой очереди.
- После `max_attempts` или permanent — DLQ. Delayed retry не является встроенной гарантией AMQP-драйвера; топология и публикация управляются приложением.

## Очистка контекста между задачами

`OperationRuntime` снимает OTel/Sentry/Monolog-контекст и сбрасывает Doctrine после каждой доставки (в `finally`), включая ошибки. Trace context каждой новой доставки извлекается из её AMQP headers; дочерние spans не переходят в следующую задачу. [JobWorkerTest](../tests/Integration/JobWorkerTest.php) проверяет успех, дубликат, retry с фактическим возвратом по TTL, permanent DLQ и исчерпание unknown-попыток.
