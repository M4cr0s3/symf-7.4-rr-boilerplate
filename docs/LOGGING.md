# Структурированное логирование

Monolog пишет JSON Lines в `stderr` каждого PHP-процесса. Docker logging stream собирает stdout/stderr всех процессов; собственных файловых ротаций внутри контейнеров нет. Формат — один плоский JSON-объект на строку, кодировка UTF-8; ошибки кодирования заменяются, логирование не ломает операцию.

## Каналы

`app`, `http`, `security`, `doctrine`, `redis`, `rabbitmq`, `jobs`, `outbox`, `integrations`. Все каналы направляются в один `stderr` handler; уровень задаётся `LOG_LEVEL`, в development — DEBUG, test — настраиваемый, production рекомендован INFO+ (DEBUG в prod отклоняется валидатором).

## Поля

Обязательные/типичные top-level поля:

- `timestamp` (UTC ISO-8601 с миллисекундами), `level` (нижний регистр), `channel`, `message`;
- `service`, `environment`, `release`, `role`;
- `request_id`, `correlation_id`, `operation`;
- `message_id`, `job_id` для Jobs/Outbox;
- `trace_id`, `span_id` из активного OpenTelemetry span (если есть);
- `duration_ms` для HTTP/Jobs/Outbox/внешних вызовов/медленных SQL/Redis;
- `context` — событийные поля (method/path/route/status, queue/message_type, DB operation, error class/message и т.д.);
- `extra` — оставшиеся технические поля.

Формат реализует [JsonLogFormatter](../src/Infrastructure/Logging/JsonLogFormatter.php); контекст операции добавляет [OperationContextProcessor](../src/Infrastructure/Logging/OperationContextProcessor.php) через holder, который очищается после операции.

Пример (сокращён):

```json
{"timestamp":"2026-12-19T18:13:57.240Z","level":"info","channel":"jobs","message":"jobs.processed","service":"api-skeleton","environment":"dev","role":"jobs","request_id":"…","correlation_id":"…","trace_id":"…","span_id":"…","message_id":"…","job_id":"…","duration_ms":37.42,"context":{"queue":"app.processing","message_type":"skeleton.example.requested","duplicate":false},"extra":{"operation":"jobs"}}
```

## Ключевые события

- HTTP: `http.response` (success/4xx/5xx, duration), `http.exception`, `http.unhandled_exception`; тела запросов/ответов, cookies и заголовки не логируются.
- SQL/Doctrine: `doctrine.query` (DEBUG при включённом SQL_LOGGING), `doctrine.slow_query` (warning при `SLOW_SQL_MS`), `doctrine.query_failed`; параметры запросов **никогда** не собираются и не логируются. SQL пишется только при разрешённой детализации, медленном запросе или ошибке; SQL содержит placeholders.
- Redis: `redis.operation`, `redis.slow_operation`, `redis.operation_failed` (канал redis; ключ с UUID допустим в логах, но не в labels метрик). Полные команды/значения не логируются.
- RabbitMQ/Jobs: `rabbitmq.published`, `rabbitmq.publish_failed`, `rabbitmq.published_raw`, `rabbitmq.message_received`; `jobs.processed`, `jobs.duplicate_skipped`, `jobs.handler_failed`, `jobs.retry_scheduled`, `jobs.dead_lettered`, `jobs.dead_letter_archived`, `jobs.worker_failure`. Payload сообщений не логируется.
- Outbox: `outbox.published`, `outbox.publish_failed`, `outbox.failed`, `outbox.lease_recovered`, `outbox.lease_lost_before_mark`, `outbox.mark_published_failed`, `outbox.loop_failed`.
- Integrations: `integrations.http_request(_failed)` — method, scheme+host+path без query string, status, duration; Authorization/Cookie/body/query не пишутся. Matrix: `matrix.delivery_failed` (только класс/сообщение исключения после redaction).
- Security: `security.internal_route_blocked`, `security.cors_*_denied`.

## Детализация, sampling, пороги

- `SQL_LOGGING_ENABLED=true` и `REDIS_LOGGING_ENABLED=true` включают подробный DEBUG-лог успешных операций; по умолчанию выключены. В production не рекомендуется без необходимости.
- `SLOW_SQL_MS` и `SLOW_REDIS_MS` определяют порог медленных операций.
- `LOG_SAMPLE_RATE` (0..1) применяется к успешным HTTP access-логам; ошибки 4xx/5xx логируются всегда. Это sampling только логов, не метрик/трейсов.
- В production `LOG_LEVEL=info` по умолчанию; отладочные события не попадают в поток.

## Безопасность и redaction

- Запрещено логировать пароли, токены, секреты, cookies, полные тела сообщений и внешних HTTP-запросов/ответов, лишние персданные.
- [SensitiveDataRedactor](../src/Infrastructure/Logging/SensitiveDataRedactor.php) рекурсивно маскирует ключи вида password/secret/token/authorization/cookie/api_key/dsn/payload/body и вычищает URL credentials, Bearer-токены, `password=…` в тексте; [RedactionProcessor](../src/Infrastructure/Logging/RedactionProcessor.php) применяет это к контексту/extra, formatter — дополнительно.
- Это defense-in-depth, а не разрешение передавать секреты в логи: вызывающий код обязан не помещать их в контекст. Context exception нормализуется до класса/сообщения/кода, сообщение проходит redaction.
- Sentry и Matrix не зависят от Monolog handler-ов и также не получают полные payload/секреты.

## Почему логи воркеров не ломают worker protocol

RoadRunner общается с PHP worker через pipes; обычный stdout использовать нельзя. Monolog направлен в `php://stderr`, PHP `display_errors=stderr`. В конфигурации RR:

```yaml
logs:
  encoding: json
  channels:
    worker:
      mode: raw
```

`raw` не добавляет к строкам PHP-воркера префикс/обёртку, поэтому они приходят в Docker logs как исходные JSON Lines. Собственные сообщения RoadRunner тоже JSON (`encoding: json`). Проверено на живом контейнере: строки `"channel":"http"`/`"channel":"jobs"` не обёрнуты в logfmt.

