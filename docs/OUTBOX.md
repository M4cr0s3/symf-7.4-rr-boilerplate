# Transactional Outbox

Outbox связывает бизнес-транзакцию MySQL с публикацией в RabbitMQ. [OutboxWriter](../src/Infrastructure/Messaging/OutboxWriter.php) вставляет запись через то же DBAL-соединение внутри уже открытой транзакции; вызов вне транзакции запрещён (`LogicException`). В [ExampleService](../src/Application/Service/ExampleService.php) `persist/flush` сущности и outbox insert выполняются в одном `Connection::transactional`; ошибка любого шага откатывает оба изменения. Это проверено [OutboxRepositoryTest](../tests/Integration/OutboxRepositoryTest.php).

## Таблица `outbox_messages`

Поля: `id` PK, `message_id` unique, `queue_name`, `message_type`, `payload` JSON, `headers` JSON, `status`, `attempts`, `available_at`, `created_at`, `published_at`, `last_error`, `locked_at`, `locked_until`, `locked_by`.

Статусы: `pending → processing → published | failed`; `processing → pending` при retry или восстановлении lease.

Индексы: unique `message_id`; `(status, available_at)` для захвата; `(created_at)`; `(status, locked_until)` для восстановления.

## Алгоритм publisher

[OutboxPublisher](../src/Infrastructure/Messaging/OutboxPublisher.php) — отдельный процесс `php bin/console app:outbox:work`, не Jobs consumer. Один экземпляр (или несколько конкурирующих) циклически:

1. **Восстановление lease.** `processing` с `locked_until < now`: при `attempts >= max` → `failed`; иначе → `pending`, available_at=now, locks=NULL.
2. **Короткий claim.** В отдельной транзакции:
   ```sql
   SELECT * FROM outbox_messages
   WHERE status='pending' AND available_at <= :now
   ORDER BY id LIMIT :batch
   FOR UPDATE SKIP LOCKED;
   UPDATE outbox_messages SET status='processing', locked_at=:now,
     locked_until=:now+lease, locked_by=:owner, attempts=attempts+1
   WHERE id IN (...);
   COMMIT;
   ```
   Сетевая публикация в этой транзакции не выполняется.
3. **Публикация вне транзакции.** Envelope собирается из записи; trace context из `headers` становится родителем, дочерний producer span инъектируется в AMQP-заголовки. Publisher подтверждает доставку и проверяет возврат unroutable сообщения.
4. **Условное завершение.** `UPDATE ... SET status='published', published_at=:now, locks=NULL WHERE id=:id AND status='processing' AND locked_by=:owner`. Если строка изменена другим владельцем (lease истёк) — `updated=0`, лог `outbox.lease_lost_before_mark`; чужой результат не перезаписывается.
5. **Ошибка.** Если попыток меньше максимума — `pending` с `available_at = now + min(max, base*2^(attempts-1)) * jitter(0.8..1.2)`, `last_error` (без секретов, обрезается), locks очищаются. Иначе — `failed`; пишется critical-лог и агрегируемое Matrix-уведомление. Если не удалось записать результат в MySQL, запись остаётся `processing` и будет восстановлена после истечения lease.

Публикация может быть повторена после падения между подтверждением брокера и обновлением MySQL; `message_id` и идемпотентность consumer покрывают этот случай. Потеря при аварии не гарантируется только если запись не была закоммичена в MySQL.

## Lease и конкурентность

- `locked_by` = hostname:pid:uuid экземпляра publisher; условные UPDATE не дают старому владельцу отметить строку после истечения lease.
- `OUTBOX_PUBLISH_TIMEOUT` — единый бюджет попытки публикации: из него вычитается время TCP/auth handshake и открытия confirm-канала, а оставшееся время используется для ожидания publisher confirm/return. Жёстко зашитых 10 секунд ожидания и отдельных 3 секунд на connect больше нет. При исчерпании бюджета ожидание прерывается, соединение принудительно закрывается, запись учитывается как ошибка попытки. `OUTBOX_LEASE_SECONDS` не короче `OUTBOX_PUBLISH_TIMEOUT` (проверяется при старте). Если процесс publisher-а завис или упал, lease может истечь, и запись будет взята другим publisher-ом; дубликат допустим.
- Несколько publisher-ов конкурируют через `SKIP LOCKED`; fork-тест с двумя независимыми соединениями и 24 записями подтвердил, что каждая запись захвачена ровно одним владельцем и все опубликованы.

## Ошибки и уведомления

Ошибки Outbox логируются каналом `outbox` (`outbox.publish_failed`, `outbox.failed`, `outbox.lease_recovered`, `outbox.mark_published_failed`), учитываются в Sentry и метриках. Исчерпавшие попытки записи остаются в `failed` для ручного разбора. Это **не DLQ сообщений потребителей**. Восстановление `failed` после устранения причины: сбросить запись в `pending` контролируемой операционной процедурой/скриптом (см. [OPERATIONS.md](OPERATIONS.md)).

`app:outbox:work --once` обрабатывает один батч и завершается (удобно для cron/отладки). Основной режим — долгоживущий цикл с heartbeat в `/tmp/outbox-heartbeat`, обработкой SIGTERM/SIGINT, ограничением памяти (`OUTBOX_MEMORY_LIMIT_MB`, по умолчанию 128), `forceFlush/shutdown` OTel при завершении.

## Метрики

В Outbox-контейнере management listener (`:8081/metrics`, только внутренняя сеть) отдаёт DB-derived Prometheus gauges: `app_outbox_pending`, `app_outbox_processing`, `app_outbox_published`, `app_outbox_failed`, `app_outbox_error_rows`, `app_outbox_attempts`, `app_outbox_oldest_pending_age_seconds`, `app_outbox_publication_delay_seconds_avg/max`. Они вычисляются SQL по `outbox_messages` на каждый scrape. Подробно: [METRICS.md](METRICS.md).
