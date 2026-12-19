# Sentry, Matrix и Buggregator Trap

Все три интеграции изолированы от основного сценария: их сбой не должен ломать HTTP-запрос, Job или Outbox. Sentinel-данные не содержат полные payload, токены и cookies.

## Sentry

Реализация — [SentryReporter](../src/Infrastructure/Observability/SentryReporter.php) на `sentry/sentry`; Monolog handler в Sentry не используется.

- включается только при непустом `SENTRY_DSN`; без DSN методы — no-op, приложение работает без ошибок;
- параметры: `SENTRY_ENVIRONMENT`, `RELEASE_VERSION`, `SENTRY_TRACES_SAMPLE_RATE` (по умолчанию 0), `send_default_pii=false`, `attach_stacktrace=false`;
- на каждую операцию `beginOperation` кладёт в scope теги `operation`, `request_id`, `correlation_id`, `message_id`/`job_id`; `endOperation` снимает scope;
- `report()` добавляет `trace_id`/`span_id` активного OpenTelemetry span в теги и контекст `otel`, нормализует extra через redactor, устанавливает fingerprint по классу/файлу/строке, вызывает `captureException` и `flush`;
- ошибки Sentry SDK проглатываются, чтобы не влиять на бизнес-операцию.

Где вызывается:

- HTTP 5xx — [ApiExceptionSubscriber](../src/Http/EventSubscriber/ApiExceptionSubscriber.php) и fallback [public/http.php](../public/http.php); 4xx не отправляются как исключения;
- ошибки Job: handler failures, worker/infrastructure failure, ошибки DLQ-архиватора — [JobWorker](../src/Infrastructure/Messaging/JobWorker.php);
- Outbox: ошибки публикации/отметки статуса/цикла — [OutboxPublisher](../src/Infrastructure/Messaging/OutboxPublisher.php);
- внешние HTTP-вызовы: transport-ошибки в [ObservedHttpClient](../src/Infrastructure/Http/ObservedHttpClient.php).

Проверка без реального DSN: unit-тесты контекста/redaction и [TracingTest](../tests/Unit/Infrastructure/Observability/TracingTest.php); `SentryReporter` покрыт отсутствием сетевых вызовов при пустом DSN. В dev override `SENTRY_DSN` по умолчанию указывает на локальный Buggregator (`http://sentry@buggregator:8000/1`). Выполнен локальный smoke: [smoke-sentry.php](../scripts/smoke-sentry.php) отправил событие, Buggregator `/api/events` вернул событие типа `sentry`:

```bash
docker compose run --rm --no-deps -v "$PWD:/app" app-http php scripts/smoke-sentry.php
```

Для реального внешнего Sentry задайте тестовый DSN в окружении и спровоцируйте 5xx/ошибку Job. Реальные production-учётные данные в Git не хранятся.

## Matrix / Element: критические уведомления

[CriticalAlertNotifier](../src/Infrastructure/Observability/CriticalAlertNotifier.php) отправляет сообщения через Matrix Client-Server API:

```text
PUT {MATRIX_HOMESERVER_URL}/_matrix/client/v3/rooms/{urlencoded roomId}/send/m.room.message/{txnId}
Authorization: Bearer {MATRIX_ACCESS_TOKEN}
{"msgtype":"m.text","body":"…"}
```

Включается `MATRIX_ENABLED=true`, требует URL homeserver, room id и access token (валидируются при старте). Используется только для критических инцидентов; уровень отправителя сравнивается с `MATRIX_NOTIFY_LEVEL` (по умолчанию `critical`). Ниже уровня уведомления отбрасываются.

Механизмы:

- **Агрегация и подавление:** состояние per-fingerprint в `app.alerts.cache` (Redis). При пороге `MATRIX_ALERT_THRESHOLD` и истечении окна rate limit отправляется одно сообщение с числом повторов; последующие события в окне только увеличивают счётчик. При недоступности Redis используется process-local fallback.
- **Rate limiting:** не чаще `MATRIX_RATE_LIMIT_SECONDS` на fingerprint.
- **DLQ growth:** `recordDlqGrowth(queue)` считает новые dead-letter события и отправляет одно агрегированное сообщение только при достижении `MATRIX_DLQ_GROWTH_THRESHOLD`; окно — max(rate limit, dedup window). Не отдельное уведомление на каждое сообщение.
- **Recovery:** `resolve(fingerprint, message)` отправляет `[RECOVERED]`, только если инцидент был открыт, затем закрывает его; `resolveDlq(queue)` вызывается, когда после retry/purge в реестре не осталось dead-записей.
- **Ошибки доставки:** HTTP timeout (`MATRIX_HTTP_TIMEOUT`), non-2xx, transport errors перехватываются; пишется `matrix.delivery_failed` в канал integrations (после redaction), вызывающий код получает `false`, исключение не пробрасывается. Состояние last_sent обновляется, чтобы не устраивать шторм повторов.
- **Безопасность:** токен не логируется; сообщения не содержат payload/секретов, только фиксированные описания и безопасные контекстные поля.

Покрытие без реального homeserver: [CriticalAlertNotifierTest](../tests/Unit/Infrastructure/Observability/CriticalAlertNotifierTest.php) — MockHttpClient проверяет метод/URL/тело, порог, агрегацию, подавление, recovery, DLQ-агрегацию и безопасное проглатывание 503. Для живого smoke передайте тестовые Matrix URL/room/token через окружение.

## Buggregator Trap (только development)

- сервис `buggregator` определён только в [compose.override.yaml](../compose.override.yaml): `ghcr.io/buggregator/server:2.21.0`; UI — `127.0.0.1:8000`;
- dev override задаёт `TRAP_ENABLED=true`, `VAR_DUMPER_FORMAT=server`, `VAR_DUMPER_SERVER=buggregator:9912`, а также OTLP endpoint `http://buggregator:8000` (OTLP/HTTP и UI на одном порту) для локального просмотра трейсов;
- [DebugTrap](../src/Infrastructure/Observability/DebugTrap.php) проверяет `TRAP_ENABLED`, непринадлежность production и наличие функции `trap()`; значения предварительно проходят `SensitiveDataRedactor`. В production пакет `buggregator/trap` отсутствует (dev-dependency), а `TRAP_ENABLED=true` в prod отклоняется валидатором;
- проверочная команда:

```bash
docker compose run --rm --no-deps app-http php bin/console app:debug:trap "diagnostic probe"
```

  В dev она возвращает `Diagnostic value sent to Trap.`, значение появляется в Buggregator UI. В production-образе команда сообщает, что Trap недоступен/выключен, и не пытается отправлять данные.
- Trap нельзя использовать для реальных секретов/чувствительных данных; redaction — дополнительная защита, а не основание передавать такие данные.
