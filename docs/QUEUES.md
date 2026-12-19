# RabbitMQ: очереди и топология

Используются RabbitMQ 4.2.9, AMQP 0.9.1, classic queues. Symfony Messenger и PHP-брокер без AMQP не используются. Exchange и все очереди durable, сообщения persistent.

## Именование

| Сущность | Имя | Purpose |
|---|---|---|
| Exchange | `app.events` (direct, durable) | единый exchange приложения |
| Work queue | `<направление>`, например `app.processing` | основная обработка |
| Retry queue | `<направление>.retry.<ttl>s`, например `app.processing.retry.12s` | TTL-полоса задержки |
| DLQ | `<направление>.dlq` | терминальные сообщения направления |
| Routing key work | `<направление>` | привязка work queue |
| Routing key retry | `retry.<направление>.<ttl>` | привязка TTL-очереди |
| Routing key DLQ | `<направление>.dlq` | привязка DLQ |

Начальные направления: `app.notifications`, `app.integrations`, `app.processing`, `app.maintenance`. Их количество и параметры расширяются через `config/messaging.yaml`; при старте Jobs/Outbox вызывается идемпотентная декларация `app:queue:setup`, а `render-jobs-config.php` создаёт pipelines/pools.

## Аргументы очередей

- Work queue: `x-dead-letter-exchange=app.events`, `x-dead-letter-routing-key=<queue>.dlq` (аварийный DLX, если consumer явно NACK без requeue).
- Retry queue: `x-message-ttl=<ttl*1000>`, `x-dead-letter-exchange=app.events`, `x-dead-letter-routing-key=<queue>`.
- DLQ: без TTL; терминальные сообщения потребляются архиватором DLQ.

RabbitMQ TTL и DLX — механизм задержки. При истечении TTL сообщение возвращается в work queue. Jitter достигается выбором одной из TTL-полос, а не per-message expiration в общей очереди; это исключает блокировку коротких задержек длинными.

## RoadRunner конфигурация

Для каждого направления создаётся work pipeline (`driver: amqp`, `queue.name=<queue>`, `routing_key=<queue>`, `prefetch` из messaging config) и DLQ pipeline. Каждому назначен собственный named pool:

- `work_<safe_name>` — обработка сообщений направления;
- `dlq_<safe_name>` — архиватор DLQ направления.

Число worker-процессов каждого пула задаётся отдельно (см. [CONFIGURATION.md](CONFIGURATION.md)). AMQP connection в `.rr.yaml`/render-конфиге — `rabbit` (`AMQP_URL`), source of truth — окружение. Очереди/пайплайны объявляются с `durable: true`, `auto_delete: false`, `delete_on_stop: false`, `requeue_on_fail: false`, `auto_ack=false`.

## Публикация

Для Outbox и retry/DLQ используется [ReliablePublisher](../src/Infrastructure/Messaging/ReliablePublisher.php) на php-amqplib, а не Jobs RPC push:

- `confirm_select()` и ожидание publisher confirm;
- `mandatory=true` и `set_return_listener()` для проверки фактической маршрутизации;
- `basic.nack` или returned message → `PublishException` (outbox выполнит ограниченный retry);
- persistent delivery, `message_id`/`correlation_id`, W3C trace headers;
- таймаут подтверждаемой публикации (`OUTBOX_PUBLISH_TIMEOUT`) — общий бюджет на TCP/auth handshake, открытие confirm-канала и ожидание confirm/return; при разрыве или исчерпании бюджета соединение принудительно сбрасывается; результат считается неопределённым (возможна повторная публикация, потребители идемпотентны).

Producer-only pipeline RoadRunner без mandatory/return не используется для надёжной публикации. Это зафиксировано в PoC.

## Метрики RabbitMQ

В образ RabbitMQ установлены plugins `rabbitmq_management` и `rabbitmq_prometheus`; конфигурация — [docker/rabbitmq/rabbitmq.conf](../docker/rabbitmq/rabbitmq.conf), [enabled_plugins](../docker/rabbitmq/enabled_plugins). Внутри Docker-сети (не на хосте) доступен `http://rabbitmq:15692/metrics`:

- `rabbitmq_queue_messages_ready` — ready/depth;
- `rabbitmq_queue_messages_unacked` — unacked;
- `rabbitmq_queue_messages` — queue depth;
- `rabbitmq_queue_consumers` — consumer activity;
- метрики по DLQ-очередям имеют label `queue="app.processing.dlq"` и т.п.

Проверка: `docker compose exec app-http curl -fsS http://rabbitmq:15692/metrics | grep rabbitmq_queue_`. Management UI публикуется только в dev overlay на loopback `:15672`. Prometheus/Grafana не разворачиваются; endpoint готов для будущего scrape.

## DLQ-топология и архиватор

Терминальная очередь каждого направления — `<queue>.dlq`. Её потребляет отдельный named pool `dlq_<safe_name>` в Jobs-контейнере. [DlqArchiver](../src/Infrastructure/Messaging/DlqArchiver.php) идемпотентно переносит сообщение в MySQL-реестр `dead_letter_messages` (ключ события — `message_id + dlq_event_id`), затем ACK-ает DLQ-доставку. При сбое БД сообщение не ACK-ается и будет доставлено повторно. Малформленные байты сохраняются в `envelope` как base64 raw payload с флагом `malformed` и не допускают автоматический replay.

DLQ Outbox Publisher (недоставленные публикации) — это строки `outbox_messages` со статусом `failed`/ошибками, а не сообщения DLQ-очередей. Их нельзя смешивать.
