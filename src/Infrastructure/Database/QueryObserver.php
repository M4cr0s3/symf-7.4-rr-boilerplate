<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\Tracing;
use OpenTelemetry\API\Trace\SpanKind;

final readonly class QueryObserver
{
    public function __construct(
        private Tracing $tracing,
        private ChannelLoggerFactory $loggers,
        private RuntimeConfig $config,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function observe(string $sql, callable $operation): mixed
    {
        $operationName = $this->operationName($sql);
        $attributes = [
            'db.system.name' => 'mysql',
            'db.operation.name' => $operationName,
        ];
        if ($this->config->sqlLoggingEnabled) {
            $attributes['db.query.text'] = $sql;
        }

        $span = $this->tracing->startSpan('db.query', $attributes, SpanKind::KIND_CLIENT);
        $startedAt = hrtime(true);
        $error = null;
        $result = null;

        try {
            $result = $operation();

            return $result;
        } catch (\Throwable $exception) {
            $error = $exception;
            throw $exception;
        } finally {
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
            $context = ['duration_ms' => $durationMs, 'db_operation' => $operationName];
            $slow = $durationMs >= $this->config->slowSqlMs;

            if (null !== $error || $slow || $this->config->sqlLoggingEnabled) {
                // Parameters are deliberately never collected or logged. Only the
                // placeholder SQL sent by DBAL is recorded, and only when needed.
                $context['sql'] = $sql;
            }

            try {
                $logger = $this->loggers->get('doctrine');
                if (null !== $error) {
                    $context['exception'] = $error;
                    $logger->error('doctrine.query_failed', $context);
                } elseif ($slow) {
                    $logger->warning('doctrine.slow_query', $context);
                } elseif ($this->config->sqlLoggingEnabled) {
                    $logger->debug('doctrine.query', $context);
                }
            } catch (\Throwable) {
                // Logging failures must never replace the database result or error.
            }

            $span->end($error);
        }
    }

    private function operationName(string $sql): string
    {
        $trimmed = ltrim($sql);
        $token = strtok($trimmed, " \t\n\r");

        return false === $token ? 'UNKNOWN' : strtoupper($token);
    }
}
