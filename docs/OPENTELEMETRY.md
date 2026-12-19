# OpenTelemetry

Используется OpenTelemetry PHP SDK (`open-telemetry/sdk`, API, OTLP/HTTP exporter) с ручным инструментарием в приложении; автоинструментарий не обязателен. Collector, Tempo и Jaeger в первую версию не входят.

## Конфигурация

- `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` (полный URL) или `OTEL_EXPORTER_OTLP_ENDPOINT` (базовый; приложение добавит `/v1/traces`);
- `OTEL_SERVICE_NAME`, `RELEASE_VERSION`, `APP_ENV` — resource attributes `service.name`, `service.version`, `deployment.environment.name`; `service.instance.id` = hostname процесса;
- `OTEL_TRACES_SAMPLER_RATIO` — head-based `ParentBased(TraceIdRatioBased)`; по умолчанию 0.1;
- `OTEL_TRACES_PROCESSOR` — `batch` (production, default) или `simple`;
- протокол экспорта — OTLP/HTTP binary protobuf (`application/x-protobuf`), endpoint по умолчанию дополняется `/v1/traces`;
- если endpoint пуст — создаётся SDK provider с `AlwaysOffSampler` и без exporter-а, приложение работает без ошибок и сетевых попыток.

Dev override направляет OTLP/HTTP в локальный Buggregator (`http://buggregator:8000`; exporter добавляет `/v1/traces`, `batch` processor и `OTEL_TRACES_SAMPLER_RATIO` по умолчанию `0.1`, значение можно переопределить из `.env`). У Buggregator 2.21 OTLP/HTTP и UI используют общий порт 8000; отдельного gRPC/4318 listener нет. Production — только при явно заданном endpoint. TLS/авторизация OTLP-приёмника настраиваются на уровне сети/будущего коллектора.

## Что трассируется

| Поток | Span | Kind | Ключевые атрибуты |
|---|---|---|---|
| HTTP | `HTTP <METHOD>` | SERVER | method, url.path, request_id, correlation_id |
| HTTP downstream | Symfony subscribers/metrics в рамках того же trace | — | — |
| Job | `jobs.process` (или `jobs.archive_dead_letter`) | CONSUMER | messaging.system=rabbitmq, destination queue, operation, message.type |
| Outbox poll (recover + claim) | `outbox.poll` | INTERNAL | app.operation=outbox, outbox.batch_size; `db.query` одного тика — дочерние |
| Outbox publish attempt | `outbox.publish` | PRODUCER | destination queue, message.type, outbox.attempt |
| AMQP publish | `rabbitmq.publish` | PRODUCER | exchange, routing key, message.type |
| DB | `db.query` | CLIENT | db.system.name=mysql, db.operation.name; SQL-текст только при включённом SQL logging |
| Redis cache | `cache.get/put/delete` | CLIENT | cache.system=redis, cache.operation |
| External HTTP | `http.client.request` | CLIENT | method, server.address, url.path (без query) |

Trace context:

- **HTTP:** входящие `traceparent`/`tracestate` извлекаются W3C propagator; исходящие внешние HTTP-вызовы (ObservedHttpClient) получают актуальные W3C-заголовки.
- **RabbitMQ:** при Outbox-создании trace context сохраняется в outbox `headers`; при публикации создаётся producer-span, его `traceparent` инъектируется в тело envelope (headers) и AMQP `rr_headers`; consumer извлекает его из AMQP headers и создаёт CONSUMER-span. Retry-публикация также создаёт дочерний producer-span и обновляет trace context следующей доставки. Интеграционный тест [ReliablePublisherTest](../tests/Integration/ReliablePublisherTest.php) проверяет совпадение trace id и наличие `traceparent` в сообщении.
- **Outbox:** publisher-попытка продолжает trace исходного HTTP-запроса (из сохранённых headers), а не начинает бесконечно новый при каждом retry.
- **Outbox poll:** холостой опрос Outbox выполняется под одним корневым span `outbox.poll` на тик (`OUTBOX_POLL_INTERVAL_MS`); запросы recovery/claim входят в него дочерними `db.query`, а не образуют отдельные trace на каждый SQL-запрос.

## Завершение и очистка

[SpanHandle](../src/Infrastructure/Observability/SpanHandle.php) хранит span и OTel scope; `end()` записывает ошибку (если есть), завершает span и отсоединяет scope. [OperationRuntime](../src/Infrastructure/Runtime/OperationRuntime.php) вызывает его в `finally` для каждого HTTP-запроса/Job/DLQ-архивации/попытки Outbox. Корневой span `outbox.poll` завершается в `finally` метода опроса OutboxPublisher, в том числе при ошибке recovery/claim. Вложенные spans (`db.query`, `rabbitmq.publish`, `cache.*`, `http.client.*`) также завершаются в `finally`; после этого контекст возвращается к родителю, а после корневого span — к пустому.

Тесты: [TracingTest](../tests/Unit/Infrastructure/Observability/TracingTest.php) — вложенные spans, одинаковый trace id и detach после нормального и ошибочного завершения; [ReliablePublisherTest](../tests/Integration/ReliablePublisherTest.php) — извлечение/инъекция traceparent.

## Sentry correlation

Sentry SDK не заменяет OTel и работает независимо от Monolog. В момент `report()` [SentryReporter](../src/Infrastructure/Observability/SentryReporter.php) добавляет в scope теги/контекст `otel.trace_id`, `otel.span_id` активного span, а также operation context. События Sentry можно сопоставить с распределённым трейсом по этим идентификаторам. Sentry sampling (`SENTRY_TRACES_SAMPLE_RATE`) независим от OTel sampling и по умолчанию 0.

## Отсутствие OTLP endpoint

Пустой endpoint -> `AlwaysOffSampler`, нет exporter-а/фоновых отправок; приложение и тесты работают без Collector-а и без предупреждений. Ошибки экспорта (недоступный collector) не должны влиять на бизнес-операции: используются SDK batch/simple processors и завершение в `finally`; shutdown/forceFlush вызывается при штатном завершении воркеров/outbox.
