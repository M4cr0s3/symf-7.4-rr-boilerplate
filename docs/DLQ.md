# Dead Letter Queue и операторские команды

Для каждого направления есть терминальная очередь `<queue>.dlq`. Consumer никогда не зацикливает бесконечный `NACK requeue=true`: permanent/исчерпавшие попытки сообщения публикуются в DLQ с подтверждением, затем исходная доставка ACK-ается.

## Реестр DLQ

RabbitMQ classic queue не позволяет надёжно искать сообщение по `message_id`. Поэтому DLQ-очередь остаётся терминальным транспортом, а [DlqArchiver](../src/Infrastructure/Messaging/DlqArchiver.php) в отдельном named pool потребляет её и идемпотентно пишет в MySQL-таблицу `dead_letter_messages`:

- `message_id` unique — исходный ID сохраняется;
- `queue_name` — исходное функциональное направление;
- `message_type`, `schema_version`, `correlation_id`, `envelope` JSON, `headers` JSON;
- `attempts`, `failure_class` (transient/permanent/unknown/invalid_message), `error`;
- `first_dead_at`, `last_dead_at`, `dead_letter_count`, `status` (`dead` → `replayed`), `replayed_at`, `last_dlq_event_id`.

`dlq_event_id` создаётся при каждой терминальной отправке; повторная доставка того же DLQ-сообщения (например, падение до ACK архиватора) не увеличивает `dead_letter_count`. Новое реальное попадание того же исходного `message_id` после replay — увеличивает. После записи в MySQL архиватор ACK-ает DLQ-доставку. При ошибке БД ACK не выполняется, RabbitMQ доставит сообщение снова. Мальформленные payload сохраняются как `raw_payload_base64` с `malformed=true`.

## Console-команды

Все команды работают с MySQL-реестром и доступны только из операционной среды (в контейнере), публичного API управления DLQ нет.

| Команда | Назначение |
|---|---|
| `app:queue:dlq:stats [--queue=...]` | агрегированные total/dead/replayed по направлениям |
| `app:queue:dlq:list <queue> [--limit=50]` | список записей очереди (limit 1..200) |
| `app:queue:dlq:show <message_id>` | полный JSON записи, включая envelope/payload/headers/error |
| `app:queue:dlq:retry <message_id> [--actor=...] [--force]` | запросить replay одного сообщения |
| `app:queue:dlq:retry-all <queue> [--limit=10] [--actor=...] [--force]` | пакетный replay, limit 1..100 |
| `app:queue:dlq:purge <message_id> [--actor=...] [--force]` | безвозвратно удалить запись из реестра |

Пример:

```bash
docker compose exec app-http php bin/console app:queue:dlq:stats
docker compose exec app-http php bin/console app:queue:dlq:list app.processing --limit=20
docker compose exec app-http php bin/console app:queue:dlq:show <uuid>
docker compose exec app-http php bin/console app:queue:dlq:retry <uuid> --actor oncall
docker compose exec app-http php bin/console app:queue:dlq:purge <uuid> --actor oncall --force
```

`retry`/`retry-all`/`purge` требуют подтверждения в интерактивном режиме; при `--no-interaction` без `--force` команда отказывает. `--actor` (или `OPERATOR_NAME`/`USER`) пишется в аудит. Повторный `retry` уже воспроизведённого сообщения отклоняется.

## Replay

`DlqService::retry` в одной MySQL-транзакции блокирует строку DLQ (`FOR UPDATE`), проверяет допустимость payload, сбрасывает/создаёт строку Outbox с **тем же `message_id`** и correlation id, переводит DLQ-запись в `replayed`, пишет `operator_audit_log(action='dlq.retry')`. Использование Outbox гарантирует надёжную публикацию после команды; сам replay выполняется с новым retry-бюджетом (attempt=1), но consumer увидит сохранённый `message_id` и применит идемпотентность. Если исходная строка Outbox уже есть (unique message_id), она сбрасывается в `pending` (attempts=0, published_at=NULL), а не дублируется. `retry-all` делает не более `--limit` попыток; итог и ошибки выводятся, пишется `dlq.retry_all` аудит.

Мальформленные сообщения автоматически не воспроизводятся: их нужно разобрать через `show` и опубликовать заново осознанно. `purge` удаляет только запись реестра после ACK архиватора; исходная запись Outbox не удаляется.

## Уведомления и аудит

Архиватор передаёт событие в `CriticalAlertNotifier::recordDlqGrowth(queue)`: уведомления агрегируются (порог `MATRIX_DLQ_GROWTH_THRESHOLD`, окно `MATRIX_DEDUP_WINDOW_SECONDS`/rate limit), а не отправляются на каждое сообщение. Когда после retry/purge в очереди не остаётся `dead`-записей, отправляется recovery. Ошибка Matrix не влияет на архивацию/команды. Все опасные ручные действия пишутся в `operator_audit_log` (action, actor, message_id, queue, details JSON, created_at). Контроль доступа — на уровне операционной среды (доступ к контейнеру/CLI).

