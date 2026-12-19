# HTTP API

## Контракт

Базовая версия: `/api/v1`. Версия API не связана с релизом приложения. Спецификация OpenAPI 3.1 генерируется [NelmioApiDocBundle](https://symfony.com/bundles/NelmioApiDocBundle/current/index.html): операции — из OpenAPI-атрибутов контроллеров, общие схемы/ответы — из `nelmio_api_doc.documentation` в [config/packages/nelmio_api_doc.yaml](../config/packages/nelmio_api_doc.yaml). Закоммиченный снимок для внешних потребителей: [openapi/openapi.yaml](../openapi/openapi.yaml); его синхронность с генератором проверяет `OpenApiDocumentationSyncTest`. Обновить снимок: `php bin/console nelmio:apidoc:dump --format=yaml > openapi/openapi.yaml`.

В development доступны `/docs` (Swagger UI), `/docs/openapi.yaml`, `/docs/openapi.json`. UI рендерится Nelmio в режиме `assets_mode: offline`: Swagger UI JS/CSS берутся из vendor-пакета и встраиваются в страницу, внешних запросов к CDN нет. В production UI отключён (`SWAGGER_UI_ENABLED=false` по умолчанию); спецификация остаётся в репозитории/образе и может публиковаться отдельным процессом документации.

### Успешный ответ

```json
{
  "data": {},
  "meta": {
    "request_id": "019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35",
    "correlation_id": "019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a36"
  }
}
```

`request_id` и `correlation_id` — UUID. `request_id` всегда генерируется сервером заново для операции. Входящий `X-Correlation-ID` принимается только в формате UUID и переносится в ответ/логи; иначе создаётся новый. Оба значения дублируются заголовками `X-Request-ID`, `X-Correlation-ID`.

### Ошибка

```json
{
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "Validation failed",
    "details": [
      {"field": "name", "message": "Name is required.", "code": "c1051bb4-…"}
    ]
  },
  "meta": {
    "request_id": "…",
    "correlation_id": "…"
  }
}
```

Стабильные коды: `VALIDATION_ERROR` (422), `INVALID_JSON` (400), `INVALID_REQUEST` (400), `UNSUPPORTED_MEDIA_TYPE` (415), `NOT_FOUND` (404), `METHOD_NOT_ALLOWED` (405), `PAYLOAD_TOO_LARGE` (413), `RATE_LIMITED` (429), `CORS_FORBIDDEN` (403), `INTERNAL_ERROR` (500). В production stack trace и текст внутреннего исключения не попадают в ответ. `Cache-Control: no-store` установлен для API/ошибок.

## Endpoints

### `POST /api/v1/examples`

Создаёт минимальный пример и (по умолчанию) запись Outbox в той же MySQL-транзакции. Это эталонный сценарий, а не предметная бизнес-логика.

```json
{
  "name": "First example",
  "description": "optional",
  "emitEvent": true
}
```

- `name`: строка 1–120, обязательна;
- `description`: строка до 2000 или `null`;
- `emitEvent`: boolean, по умолчанию `true`; при `false` Outbox-запись не создаётся.

Ответ `201`: `data` = `{id,name,description,status,createdAt,processedAt}`; `Location: /api/v1/examples/{id}`. `status` изначально `pending`, после обработки Job — `processed`.

### `GET /api/v1/examples/{id}`

Возвращает пример. Источник истины — MySQL; Redis используется как явный cache-aside с TTL и инвалидацией после Job. Недоступность Redis не ломает чтение/запись: кеш fail-open, ошибка логируется. Отсутствие записи — `404 NOT_FOUND`.

## CORS

CORS — независимая настройка приложения, не связанная с аутентификацией. `CORS_ALLOWED_ORIGINS` — список через запятую или `*`. Preflight `OPTIONS` проверяет origin, метод и запрашиваемые заголовки; запрещённый origin/метод/заголовок → `403 CORS_FORBIDDEN`. Для разрешённого origin возвращаются `Access-Control-Allow-Origin`, `Access-Control-Allow-Methods`, `Access-Control-Allow-Headers`, `Access-Control-Max-Age`, `Vary`. Фактические ответы содержат `Access-Control-Allow-Origin` и `Access-Control-Expose-Headers: X-Request-ID, X-Correlation-ID`. Credentials не включаются.

## Trusted proxies

`TRUSTED_PROXIES` — список IP/CIDR через запятую. Только для перечисленных proxy принимаются `X-Forwarded-*` (Symfony `Request::setTrustedProxies`). Пустое значение — заголовки не доверяются. Reverse proxy в первоначальную поставку не входит; TLS termination также.

## Безопасность

Symfony Security Bundle, JWT/OAuth2, пользователи, сессии, роли и готовая аутентификация отсутствуют. API stateless. Заголовки `X-User-Id`/аналогичные не создают identity и не доверяются. Вход валидируется через Symfony Validator, тела ошибок не содержат внутренних сведений. Внутренние management-маршруты недоступны через публичный HTTP-scope (см. [HEALTH.md](HEALTH.md)).

## Контрактные тесты

[OpenApiContractTest](../tests/Contract/OpenApiContractTest.php) проверяет:

- каждая `/api/...`-операция маршрутизатора присутствует в OpenAPI и наоборот;
- реальные ответы 201/200/400/415/422/404/405 валидны по JSON Schema 2020-12 (OpenAPI 3.1) с разрешёнными `$ref`;
- примеры из спецификации валидны по собственным схемам.
