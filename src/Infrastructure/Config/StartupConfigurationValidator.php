<?php

declare(strict_types=1);

namespace App\Infrastructure\Config;

final readonly class StartupConfigurationValidator
{
    private const LOG_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public function __construct(private RuntimeConfig $config)
    {
    }

    /**
     * Validates only settings required by the current process role.
     *
     * @throws InvalidConfigurationException
     */
    public function validate(string $role): void
    {
        $errors = [];
        $mainRole = 'management' === $role
            ? RuntimeConfig::envString('APP_MAIN_ROLE', 'http')
            : $role;

        if (!\in_array($this->config->environment, ['dev', 'test', 'prod'], true)) {
            $errors[] = 'APP_ENV must be one of dev, test, prod.';
        }
        if (!\in_array($this->config->timezone, \DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'APP_TIMEZONE must be a valid IANA timezone.';
        }
        if (!\in_array($this->config->logLevel, self::LOG_LEVELS, true)) {
            $errors[] = 'LOG_LEVEL is not a valid Monolog level.';
        }
        if ('prod' === $this->config->environment && 'debug' === $this->config->logLevel) {
            $errors[] = 'Production LOG_LEVEL must be INFO or higher.';
        }

        $secret = RuntimeConfig::envString('APP_SECRET');
        if ('' === $secret) {
            $errors[] = 'APP_SECRET is required.';
        } elseif ('prod' === $this->config->environment
            && (\strlen($secret) < 32 || str_contains($secret, 'dev-only') || str_contains($secret, 'change-in-production'))) {
            $errors[] = 'Production APP_SECRET must be a strong secret of at least 32 characters supplied outside Git.';
        }

        $this->validateUrl($errors, 'DATABASE_URL', $this->config->databaseUrl, ['mysql', 'mysqli']);
        $this->validateUrl($errors, 'REDIS_URL', $this->config->redisUrl, ['redis', 'rediss', 'tcp', 'tls']);

        if (\in_array($mainRole, ['jobs', 'outbox'], true)) {
            $this->validateUrl($errors, 'AMQP_URL', $this->config->amqpUrl, ['amqp', 'amqps']);
        }

        $this->ratio($errors, 'LOG_SAMPLE_RATE', $this->config->logSampleRate);
        $this->ratio($errors, 'OTEL_TRACES_SAMPLER_RATIO', $this->config->otelSamplerRatio);
        $this->ratio($errors, 'SENTRY_TRACES_SAMPLE_RATE', $this->config->sentryTracesSampleRate);
        if (!\in_array($this->config->otelProcessor, ['simple', 'batch'], true)) {
            $errors[] = 'OTEL_TRACES_PROCESSOR must be simple or batch.';
        }
        if ('' !== $this->config->otelEndpoint && false === filter_var($this->config->otelEndpoint, FILTER_VALIDATE_URL)) {
            $errors[] = 'OTEL_EXPORTER_OTLP_ENDPOINT must be a valid URL when set.';
        }

        if ($this->config->matrixEnabled) {
            if (false === filter_var($this->config->matrixHomeserverUrl, FILTER_VALIDATE_URL)) {
                $errors[] = 'MATRIX_HOMESERVER_URL must be a valid URL when Matrix alerts are enabled.';
            }
            if ('' === $this->config->matrixRoomId) {
                $errors[] = 'MATRIX_ROOM_ID is required when Matrix alerts are enabled.';
            }
            if ('' === $this->config->matrixAccessToken) {
                $errors[] = 'MATRIX_ACCESS_TOKEN is required when Matrix alerts are enabled.';
            }
            if (!\in_array($this->config->matrixNotifyLevel, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                $errors[] = 'MATRIX_NOTIFY_LEVEL is invalid.';
            }
            if ($this->config->matrixRateLimitSeconds < 1 || $this->config->matrixDedupWindowSeconds < 1) {
                $errors[] = 'Matrix rate-limit and deduplication windows must be positive.';
            }
        }

        if ($this->config->trapEnabled && 'prod' === $this->config->environment) {
            $errors[] = 'Buggregator Trap must not be enabled in production.';
        }
        if ($this->config->trapPort < 1 || $this->config->trapPort > 65535) {
            $errors[] = 'TRAP_PORT is invalid.';
        }

        $positive = [
            'CACHE_EXAMPLE_TTL' => $this->config->cacheExampleTtl,
            'CACHE_ALERTS_TTL' => $this->config->cacheAlertsTtl,
            'SLOW_SQL_MS' => $this->config->slowSqlMs,
            'SLOW_REDIS_MS' => $this->config->slowRedisMs,
            'OUTBOX_BATCH_SIZE' => $this->config->outboxBatchSize,
            'OUTBOX_POLL_INTERVAL_MS' => $this->config->outboxPollIntervalMs,
            'OUTBOX_LEASE_SECONDS' => $this->config->outboxLeaseSeconds,
            'OUTBOX_MAX_ATTEMPTS' => $this->config->outboxMaxAttempts,
            'OUTBOX_BACKOFF_BASE_MS' => $this->config->outboxBackoffBaseMs,
            'OUTBOX_BACKOFF_MAX_MS' => $this->config->outboxBackoffMaxMs,
            'OUTBOX_RECOVERY_BATCH_SIZE' => $this->config->outboxRecoveryBatchSize,
            'HTTP_WORKERS' => $this->config->httpWorkers,
            'HTTP_MAX_MEMORY_MB' => $this->config->httpMaxMemoryMb,
            'HTTP_EXEC_TTL_SECONDS' => $this->config->httpExecTtlSeconds,
            'JOBS_WORKERS' => $this->config->jobsWorkers,
            'JOBS_MAX_MEMORY_MB' => $this->config->jobsMaxMemoryMb,
            'JOBS_EXEC_TTL_SECONDS' => $this->config->jobsExecTtlSeconds,
        ];
        foreach ($positive as $name => $value) {
            if ($value < 1) {
                $errors[] = $name.' must be positive.';
            }
        }
        if ($this->config->httpMaxJobs < 0 || $this->config->jobsMaxJobs < 0) {
            $errors[] = 'HTTP_MAX_JOBS and JOBS_MAX_JOBS must be zero or positive.';
        }
        if ($this->config->outboxPublishTimeout <= 0) {
            $errors[] = 'OUTBOX_PUBLISH_TIMEOUT must be positive.';
        }
        if ($this->config->outboxLeaseSeconds < $this->config->outboxPublishTimeout) {
            $errors[] = 'OUTBOX_LEASE_SECONDS must not be shorter than OUTBOX_PUBLISH_TIMEOUT.';
        }
        if ($this->config->outboxBackoffMaxMs < $this->config->outboxBackoffBaseMs) {
            $errors[] = 'OUTBOX_BACKOFF_MAX_MS must be greater than or equal to OUTBOX_BACKOFF_BASE_MS.';
        }

        if ([] !== $errors) {
            throw new InvalidConfigurationException("Invalid configuration:\n - ".implode("\n - ", $errors));
        }
    }

    /**
     * @param list<string> $errors
     * @param list<string> $schemes
     */
    private function validateUrl(array &$errors, string $name, string $value, array $schemes): void
    {
        if ('' === $value) {
            $errors[] = $name.' is required.';

            return;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (!\in_array($scheme, $schemes, true)) {
            $errors[] = $name.' must use one of these schemes: '.implode(', ', $schemes).'.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function ratio(array &$errors, string $name, float $value): void
    {
        if ($value < 0.0 || $value > 1.0) {
            $errors[] = $name.' must be between 0 and 1.';
        }
    }
}
