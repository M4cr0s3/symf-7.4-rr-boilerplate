<?php

declare(strict_types=1);

namespace App\Infrastructure\Config;

/**
 * Typed, immutable view of environment configuration.
 *
 * Secret values are held only in memory and are never included in __debugInfo()
 * output, logs, or validation messages.
 */
final readonly class RuntimeConfig
{
    /**
     * @param list<string> $trustedProxies
     * @param list<string> $corsAllowedOrigins
     * @param list<string> $corsAllowedMethods
     * @param list<string> $corsAllowedHeaders
     */
    private function __construct(
        public string $environment,
        public bool $debug,
        public string $serviceName,
        public string $timezone,
        public string $releaseVersion,
        public string $databaseUrl,
        public string $redisUrl,
        public string $amqpUrl,
        public string $cacheNamespace,
        public int $cacheExampleTtl,
        public int $cacheAlertsTtl,
        public string $logLevel,
        public float $logSampleRate,
        public int $slowSqlMs,
        public int $slowRedisMs,
        public bool $sqlLoggingEnabled,
        public bool $redisLoggingEnabled,
        public array $trustedProxies,
        public array $corsAllowedOrigins,
        public array $corsAllowedMethods,
        public array $corsAllowedHeaders,
        public int $corsMaxAge,
        public string $otelEndpoint,
        public string $otelServiceName,
        public float $otelSamplerRatio,
        public string $otelProcessor,
        public string $sentryDsn,
        public float $sentryTracesSampleRate,
        public string $sentryEnvironment,
        public bool $matrixEnabled,
        public string $matrixHomeserverUrl,
        public string $matrixRoomId,
        public string $matrixAccessToken,
        public string $matrixNotifyLevel,
        public int $matrixRateLimitSeconds,
        public int $matrixDedupWindowSeconds,
        public int $matrixAlertThreshold,
        public float $matrixHttpTimeout,
        public int $matrixDlqGrowthThreshold,
        public bool $trapEnabled,
        public string $trapHost,
        public int $trapPort,
        public int $outboxBatchSize,
        public int $outboxPollIntervalMs,
        public int $outboxLeaseSeconds,
        public float $outboxPublishTimeout,
        public int $outboxMaxAttempts,
        public int $outboxBackoffBaseMs,
        public int $outboxBackoffMaxMs,
        public int $outboxRecoveryBatchSize,
        public bool $readinessRequireRedis,
        public int $httpWorkers,
        public int $httpMaxJobs,
        public int $httpMaxMemoryMb,
        public int $httpExecTtlSeconds,
        public int $jobsWorkers,
        public int $jobsMaxJobs,
        public int $jobsMaxMemoryMb,
        public int $jobsExecTtlSeconds,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $otelTracesEndpoint = self::envString('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT', '');
        $otelEndpoint = '' !== trim($otelTracesEndpoint)
            ? $otelTracesEndpoint
            : self::envString('OTEL_EXPORTER_OTLP_ENDPOINT', '');

        $csv = static fn (string $key): array => array_values(array_filter(
            array_map('trim', explode(',', self::envString($key, ''))),
            static fn (string $value): bool => '' !== $value,
        ));

        return new self(
            environment: self::envString('APP_ENV', 'dev'),
            debug: self::envBool('APP_DEBUG', false),
            serviceName: self::envString('APP_SERVICE', 'api-skeleton'),
            timezone: self::envString('APP_TIMEZONE', 'UTC'),
            releaseVersion: self::envString('RELEASE_VERSION', 'dev'),
            databaseUrl: self::envString('DATABASE_URL', ''),
            redisUrl: self::envString('REDIS_URL', ''),
            amqpUrl: self::envString('AMQP_URL', ''),
            cacheNamespace: self::envString('CACHE_NAMESPACE', 'api-skeleton'),
            cacheExampleTtl: self::envInt('CACHE_EXAMPLE_TTL', 60),
            cacheAlertsTtl: self::envInt('CACHE_ALERTS_TTL', 86400),
            logLevel: strtolower(self::envString('LOG_LEVEL', 'info')),
            logSampleRate: self::envFloat('LOG_SAMPLE_RATE', 1.0),
            slowSqlMs: self::envInt('SLOW_SQL_MS', 250),
            slowRedisMs: self::envInt('SLOW_REDIS_MS', 100),
            sqlLoggingEnabled: self::envBool('SQL_LOGGING_ENABLED', false),
            redisLoggingEnabled: self::envBool('REDIS_LOGGING_ENABLED', false),
            trustedProxies: $csv('TRUSTED_PROXIES'),
            corsAllowedOrigins: $csv('CORS_ALLOWED_ORIGINS'),
            corsAllowedMethods: array_map('strtoupper', $csv('CORS_ALLOWED_METHODS')),
            corsAllowedHeaders: array_map('strtolower', $csv('CORS_ALLOWED_HEADERS')),
            corsMaxAge: self::envInt('CORS_MAX_AGE', 600),
            otelEndpoint: $otelEndpoint,
            otelServiceName: self::envString('OTEL_SERVICE_NAME', self::envString('APP_SERVICE', 'api-skeleton')),
            otelSamplerRatio: self::envFloat('OTEL_TRACES_SAMPLER_RATIO', 0.1),
            otelProcessor: self::envString('OTEL_TRACES_PROCESSOR', 'batch'),
            sentryDsn: self::envString('SENTRY_DSN', ''),
            sentryTracesSampleRate: self::envFloat('SENTRY_TRACES_SAMPLE_RATE', 0.0),
            sentryEnvironment: self::envString('SENTRY_ENVIRONMENT', self::envString('APP_ENV', 'dev')),
            matrixEnabled: self::envBool('MATRIX_ENABLED', false),
            matrixHomeserverUrl: rtrim(self::envString('MATRIX_HOMESERVER_URL', ''), '/'),
            matrixRoomId: self::envString('MATRIX_ROOM_ID', ''),
            matrixAccessToken: self::envString('MATRIX_ACCESS_TOKEN', ''),
            matrixNotifyLevel: strtolower(self::envString('MATRIX_NOTIFY_LEVEL', 'critical')),
            matrixRateLimitSeconds: self::envInt('MATRIX_RATE_LIMIT_SECONDS', 60),
            matrixDedupWindowSeconds: self::envInt('MATRIX_DEDUP_WINDOW_SECONDS', 300),
            matrixAlertThreshold: self::envInt('MATRIX_ALERT_THRESHOLD', 1),
            matrixHttpTimeout: self::envFloat('MATRIX_HTTP_TIMEOUT', 2.0),
            matrixDlqGrowthThreshold: self::envInt('MATRIX_DLQ_GROWTH_THRESHOLD', 10),
            trapEnabled: self::envBool('TRAP_ENABLED', false),
            trapHost: self::envString('TRAP_HOST', 'buggregator'),
            trapPort: self::envInt('TRAP_PORT', 9912),
            outboxBatchSize: self::envInt('OUTBOX_BATCH_SIZE', 50),
            outboxPollIntervalMs: self::envInt('OUTBOX_POLL_INTERVAL_MS', 500),
            outboxLeaseSeconds: self::envInt('OUTBOX_LEASE_SECONDS', 30),
            outboxPublishTimeout: self::envFloat('OUTBOX_PUBLISH_TIMEOUT', 5.0),
            outboxMaxAttempts: self::envInt('OUTBOX_MAX_ATTEMPTS', 10),
            outboxBackoffBaseMs: self::envInt('OUTBOX_BACKOFF_BASE_MS', 1000),
            outboxBackoffMaxMs: self::envInt('OUTBOX_BACKOFF_MAX_MS', 300000),
            outboxRecoveryBatchSize: self::envInt('OUTBOX_RECOVERY_BATCH_SIZE', 100),
            readinessRequireRedis: self::envBool('READINESS_REQUIRE_REDIS', false),
            httpWorkers: self::envInt('HTTP_WORKERS', 2),
            httpMaxJobs: self::envInt('HTTP_MAX_JOBS', 1000),
            httpMaxMemoryMb: self::envInt('HTTP_MAX_MEMORY_MB', 128),
            httpExecTtlSeconds: self::envInt('HTTP_EXEC_TTL_SECONDS', 30),
            jobsWorkers: self::envInt('JOBS_WORKERS', 1),
            jobsMaxJobs: self::envInt('JOBS_MAX_JOBS', 500),
            jobsMaxMemoryMb: self::envInt('JOBS_MAX_MEMORY_MB', 128),
            jobsExecTtlSeconds: self::envInt('JOBS_EXEC_TTL_SECONDS', 60),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $data = get_object_vars($this);
        foreach (['databaseUrl', 'redisUrl', 'amqpUrl', 'matrixAccessToken', 'sentryDsn'] as $secret) {
            $data[$secret] = '' === $data[$secret] ? '' : '<redacted>';
        }

        return $data;
    }

    public static function envString(string $key, string $default = ''): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return false === $value ? $default : (string) $value;
    }

    public static function envBool(string $key, bool $default = false): bool
    {
        $raw = self::envString($key, '');
        if ('' === $raw) {
            return $default;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    public static function envInt(string $key, int $default): int
    {
        $raw = self::envString($key, '');

        return '' !== $raw && is_numeric($raw) ? (int) $raw : $default;
    }

    public static function envFloat(string $key, float $default): float
    {
        $raw = self::envString($key, '');

        return '' !== $raw && is_numeric($raw) ? (float) $raw : $default;
    }
}
