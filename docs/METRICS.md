# Метрики

Prometheus/Grafana в первую версию не входят. Каждый экземпляр приложения предоставляет собственный внутренний Prometheus-совместимый endpoint; инфраструктура публикует свои метрики. В будущем достаточно настроить scrape без переработки приложения.

## Endpoints и доступ

| Контейнер/сервис | Endpoint (внутри Docker-сети) | Содержимое |
|---|---|---|
| `app-http` | `http://<container>:9464/metrics` | RoadRunner HTTP + application metrics HTTP |
| `app-jobs` | `http://<container>:9464/metrics` | RoadRunner Jobs + application metrics Jobs |
| `outbox-publisher` | `http://<container>:8081/metrics` | DB-derived Outbox gauges |
| `rabbitmq` | `http://rabbitmq:15692/metrics` | RabbitMQ Prometheus plugin (queue depth/unacked/consumers) |

Ни один из этих портов **не публикуется на хост** в Compose. HTTP public listener — `:8080`, internal management listener — `:8081` (health; metrics Outbox). Публичный маршрут `/metrics` заблокирован для HTTP-scope (404), management `/metrics` разрешён только для Outbox main role. Проверка: `docker compose exec app-http curl -fsS http://127.0.0.1:9464/metrics`.

## Application metrics (RoadRunner Metrics plugin)

PHP workers отправляют значения по локальному RPC (`tcp://127.0.0.1:6001`) в RoadRunner Metrics plugin; collectors объявлены в конфигурации RR (`docker/rr/http.yaml`, генерируемый jobs config). Каждый экземпляр RoadRunner агрегирует значения своих workers и отдаёт собственный `/metrics`. `METRICS_ENABLED=false` отключает отправку (management worker всегда отключён, чтобы health-трафик не попадал в HTTP-метрики).

### HTTP

- `app_http_requests_total{method,route,status}` — counter;
- `app_http_request_duration_seconds{method,route}` — histogram;
- `app_http_errors_total{method,route,status}` — counter для 4xx/5xx;
- `rr_http_*` — встроенные метрики HTTP plugin: запросы/статусы, workers, память, состояние.

`method` нормализуется к GET/POST/PUT/PATCH/DELETE/OPTIONS/HEAD/OTHER; `route` — имя Symfony-маршрута или `unmatched`; `status` — HTTP-код. Сырые URL, request_id, user id и иные уникальные значения в labels не попадают.

### Jobs

- `app_jobs_processed_total{queue,outcome}` — counter; outcome ∈ `success|duplicate|retry|dead`;
- `app_jobs_duration_seconds{queue,outcome}` — histogram;
- `app_jobs_errors_total{queue,failure_class}` — counter; failure_class ∈ `transient|permanent|unknown|invalid_message`;
- `app_jobs_retries_total{queue}` — counter;
- `rr_jobs_*` — workers/pools/память/состояние Jobs plugin.

`queue` — конечное имя настроенного направления; `message_type` и `message_id` в labels не используются. Направления и типы расширяются конфигурацией; для новых значений нужны конечные наборы label-ов в RR config.

### Outbox

Outbox Publisher не обслуживает Jobs RPC; его management listener считает метрики SQL по `outbox_messages` при scrape:

- `app_outbox_pending`, `app_outbox_processing`, `app_outbox_published`, `app_outbox_failed` — gauges;
- `app_outbox_error_rows` — число строк с непустым `last_error`;
- `app_outbox_attempts` — сумма попыток публикации;
- `app_outbox_oldest_pending_age_seconds` — возраст самой старой pending/processing записи;
- `app_outbox_publication_delay_seconds_avg` и `app_outbox_publication_delay_seconds_max` — задержка enqueue→confirm по published.

Проверка: `docker compose exec outbox-publisher curl -fsS http://127.0.0.1:8081/metrics`.

### RabbitMQ

Плагин `rabbitmq_prometheus` (порт 15692, per-object metrics включены) отдаёт `rabbitmq_queue_messages_ready`, `rabbitmq_queue_messages_unacked`, `rabbitmq_queue_messages`, `rabbitmq_queue_consumers` с label `queue` (включая `<queue>.dlq`), а также exchange/connection/consumer метрики. Проверка: `docker compose exec app-http curl -fsS http://rabbitmq:15692/metrics | grep rabbitmq_queue_`.

### Infrastructure

- доступность MySQL/Redis/Rabbit — readiness и dependency checks (логи/health); отдельный exporter не разворачивается;
- память/перезапуски RoadRunner workers — встроенные `rr_http_worker_memory_bytes`, `rr_http_total_workers`, `rr_http_workers_ready/working/invalid`, `rr_jobs_*`, process/go runtime collectors;
- CPU/память контейнеров — Docker/cAdvisor в будущем; Compose задаёт limits;
- Redis cache hit/miss как отдельные метрики не вводятся; события ошибок/задержек доступны в логах и OTel.

## Cardinality и ограничения

В metric labels запрещены `message_id`, `request_id`, `correlation_id`, `job_id`, динамические URL/path, email, произвольный пользовательский контент. Имена message_type не вынесены в labels (в логах/трейсах — да). HTTP route — имя маршрута, а не path. Sampling метрик не применяется; sampling логов не влияет на счётчики.

Prometheus scrape следует настроить на каждый экземпляр отдельно (Docker DNS/сервис-дискавери); каждый replica отдаёт свой endpoint и свои worker-метрики, агрегация между репликами — задача будущего Prometheus.

