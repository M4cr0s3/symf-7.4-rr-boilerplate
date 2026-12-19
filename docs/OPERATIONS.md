# Эксплуатационный runbook

## Ежедневные проверки

```bash
docker compose ps
docker compose logs --since=15m app-http app-jobs outbox-publisher
docker compose exec app-http php bin/console app:queue:dlq:stats
docker compose exec app-http curl -fsS http://127.0.0.1:8081/internal/health/dependencies
```

Логи — JSON Lines в Docker logging stream; канал/поля описаны в [LOGGING.md](LOGGING.md). Для машинной обработки используйте `docker compose logs --no-log-prefix --no-color <service>` и JSON-парсер. Не включайте DEBUG/SQL_LOGGING в production без необходимости.

## Production-команды

В production-контейнерах секреты читаются entrypoint-ом при старте. `docker compose exec` создаёт процесс в обход entrypoint и **не получает** экспортированные из secret-файлов переменные. Для console-команд в production используйте `run`, который проходит entrypoint и загружает секреты:

```bash
docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod \
  run --rm --no-deps app-http php bin/console app:queue:dlq:stats
```

В dev окружении переменные заданы Compose, поэтому `docker compose exec app-http php bin/console …` корректен.

## Миграции

Автоматического изменения схемы нет. Порядок production-релиза:

1. Сделать резервную копию БД/проверить обратимость (`doctrine:migrations:status`).
2. Выполнить `doctrine:migrations:migrate --no-interaction` через `run`.
3. Запустить/обновить приложения; миграции аддитивны, но конкретные релизы требуют собственного плана совместимости.

Миграции транзакционные (`transactional: true`), версионируются таблицей Doctrine Migrations. `all_or_nothing: false` — каждая миграция отдельно.

## Очереди и DLQ

- Аварийный рост DLQ: `app:queue:dlq:stats`, `app:queue:dlq:list <queue> --limit=100`; изучите `show <message_id>`, причину (`failure_class`, `error`).
- Исправили причину → `app:queue:dlq:retry <message_id> --actor <name>` (интерактивное подтверждение) или `retry-all <queue> --limit 10 --actor <name>`. Начните с малого batch; следите за DLQ и ошибками. Replay идёт через Outbox с тем же `message_id`, consumer идемпотентен.
- Удалить подтверждённо ненужное: `purge <message_id> --actor <name>` (с подтверждением). Это удаляет запись реестра и оставляет аудит.
- `app:queue:dlq:retry` на уже воспроизведённом сообщении отклоняется.
- Matrix-уведомления о росте DLQ агрегированы; восстановление отправляется, когда dead-записей очереди не осталось.
- Не путайте DLQ с `outbox_messages.status='failed'`: последние разбираются отдельно (см. ниже).

## Outbox

Проверки:

```sql
SELECT status, COUNT(*) cnt, MIN(available_at), MAX(attempts)
FROM outbox_messages GROUP BY status;
SELECT id, queue_name, message_type, attempts, last_error
FROM outbox_messages WHERE status='failed' ORDER BY id DESC LIMIT 20;
```

Метрики: `app_outbox_pending/processing/failed`, `app_outbox_oldest_pending_age_seconds`, `app_outbox_publication_delay_seconds_*` на management `/metrics` контейнера Outbox.

- `pending`, которые не забираются: проверьте процесс `outbox-publisher`, его логи, heartbeat (`/internal/health/live`), доступность MySQL и RabbitMQ.
- `processing` завис: после `locked_until` lease восстановится автоматически; при `attempts >= max` запись уйдёт в `failed`.
- `failed`: посмотрите `last_error`, устраните причину (routing/topology, права RabbitMQ, broker). После этого можно контролируемо вернуть запись в очередь, например:

```sql
UPDATE outbox_messages
SET status='pending', available_at=UTC_TIMESTAMP(6), attempts=0,
    published_at=NULL, last_error=NULL,
    locked_at=NULL, locked_until=NULL, locked_by=NULL
WHERE id = <id> AND status='failed';
```

  Это операторское действие; фиксируйте его во внешнем аудите. Повторная публикация допустима (at-least-once), consumer идемпотентен.
- Убедитесь, что топология объявлена: `php bin/console app:queue:setup` (идемпотентно); entrypoint Jobs/Outbox делает это при старте.

## RabbitMQ / Redis / MySQL

- RabbitMQ недоступен: HTTP продолжает работать; Jobs readiness=503 и не получает новые сообщения; Outbox накапливает `pending`/повторы. После восстановления RabbitMQ проверьте readiness Jobs/Outbox, глубину очередей и outbox failed. При необходимости перезапустите `app-jobs`/`outbox-publisher` (restart policy делает это автоматически при падении процесса; при временной недоступности брокера контейнеры остаются live, readiness показывает проблему).
- Redis недоступен: кеш fail-open (GET идёт в MySQL), Matrix rate-limit переходит на process-local fallback, ошибки логируются. HTTP readiness не зависит от Redis по умолчанию. После восстановления проверьте кеш; `cache:pool:clear app.examples.cache` / `app.alerts.cache` при необходимости.
- MySQL недоступен: readiness всех ролей=503, HTTP возвращает 500 `INTERNAL_ERROR` без утечки деталей, Jobs не подтверждают работу, Outbox не может обновлять статусы. После восстановления MySQL следующая операция переподключается лениво: `OperationRuntime` сбрасывает состояние ORM, но не закрывает здоровое DBAL-соединение между запросами; health checker при ошибке закрывает своё соединение.
- Проверка доступности: `/internal/health/dependencies` (внутренний management).

## Кеш

Явная инвалидация и очистка через Symfony Console:

```bash
php bin/console cache:pool:clear app.examples.cache
php bin/console cache:pool:clear app.alerts.cache
```

Логические pools, TTL и namespace (`CACHE_NAMESPACE`) описаны в [CONFIGURATION.md](CONFIGURATION.md); автоматического кеширования Doctrine-запросов нет.

## Масштабирование и перезапуск

```bash
docker compose up -d --scale app-http=3 --scale app-jobs=4
docker compose restart app-jobs
```

HTTP/Jobs независимы. Для изменения ёмкости направления используйте `JOBS_WORKERS_<SAFE_QUEUE>` и перезапуск; для выделенного набора очередей — `APP_JOBS_QUEUES`. Outbox Publisher можно масштабировать (>1) — lease/`SKIP LOCKED` обеспечивают безопасность.

## Изменение конфигурации/секретов

После изменения переменных/секретов пересоздайте затронутые контейнеры (`docker compose up -d --force-recreate`). Секреты не печатайте в shell history/логи. При ошибке валидации контейнер завершается с понятным сообщением без значений секретов; исправьте конфигурацию и повторите.

## Sentry / Matrix / Trap

- Sentry: при инциденте проверьте DSN/сеть; отсутствие DSN — штатное отключение. Поиск события по `request_id`/`correlation_id`/`trace_id`.
- Matrix: уведомления только критичные, агрегированные и rate-limited; ошибка доставки не влияет на приложение, ищите `matrix.delivery_failed` в канале integrations. Восстановление отправляется автоматически при закрытии инцидента (в т.ч. DLQ drained).
- Trap: только локально/development; в production `TRAP_ENABLED=false` и пакет отсутствует.

## Релиз

1. Обновите lock-файл осознанно, проверьте `composer audit`, PHPStan, PHP-CS-Fixer, полный PHPUnit.
2. Соберите target `production`; убедитесь, что в образе нет dev-зависимостей/тестов/.env (scripts/check-prod.sh).
3. Выполните миграции и rolling-обновление; следите за health/логами/outbox/dlq.
4. При проблемах остановите новые Jobs (readiness), дайте текущим завершиться в пределах grace; не удаляйте volumes/очереди без необходимости.
